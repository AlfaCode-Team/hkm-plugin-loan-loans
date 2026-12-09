<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\KernelException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanLoans\Domain\Services\InstalmentStatus;
use Plugins\LoanLoans\Domain\Services\LoanStatusRule;
use Plugins\LoanLoans\Domain\Services\PaymentAllocation;
use Plugins\LoanLoans\Domain\Services\PenaltyAccrual;
use Plugins\LoanLoans\Domain\Services\RepaymentPosition;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyTerms;
use Plugins\LoanLoans\Domain\ValueObjects\TimelineEvent;
use Plugins\LoanLoans\Infrastructure\Persistence\LegacyIdAllocator;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanInstallmentRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanTimelineRepository;
use Plugins\LoanSync\API\Contracts\SyncRevisionContract;

/**
 * The payments ledger: late-fee accrual, payment allocation, and reversal.
 *
 * THE SERVER OWNS THESE FIGURES. The device no longer computes a fee or an
 * allocation and syncs the answer up; every figure below is derived here, under
 * one transaction, and written with the revision it was given.
 *
 * EVERY WRITE FOLLOWS ONE SHAPE, as LoanService::create() does:
 *   1. begin
 *   2. take the revision lock (next()), which serialises every writer on this tenant
 *   3. read the loan and its schedule INSIDE the transaction, so the lock protects the read
 *   4. compute, refuse anything that breaks a rule, write under that rev
 *   5. commit, or roll back, which also returns the revision (no gap)
 *
 * NO FLOAT appears anywhere in this class. Every amount is a whole UGX integer,
 * and every amount is validated at the boundary before it is used.
 */
final class LoanLedger
{
    private const string DEVICE = 'server';

    public function __construct(
        private readonly LoanRepository $loans,
        private readonly LoanInstallmentRepository $installments,
        private readonly LoanTimelineRepository $timeline,
        private readonly LegacyIdAllocator $ids,
        private readonly SyncRevisionContract $revisions,
        private readonly TransactionManager $transaction,
        private readonly ClockPort $clock,
        private readonly Identity $identity,
    ) {
    }

    /**
     * Charge the late fees that have fallen due up to a day. Idempotent: a second run
     * on the same day finds nothing new, and writes nothing.
     *
     * @return array<string, mixed>  the loan's position, plus `accrued` (whole UGX added now)
     */
    public function accrue(int $loanId, ?string $asOf): array
    {
        $day = $this->day($asOf);
        $now = $this->clock->now();

        $this->transaction->begin();

        try {
            $rev    = $this->revisions->next();
            $result = $this->accrueWithin($loanId, $day, $rev, $now);

            $result['wrote'] ? $this->transaction->commit() : $this->transaction->rollback();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The late fees could not be calculated.');
        }

        return $this->positionOf($loanId, $day) + ['accrued' => $result['added']];
    }

    /**
     * Take money against a loan: the late fee first, then the loan itself.
     *
     * @param array<string, mixed> $payment  amount (whole UGX, > 0), paidOn (Y-m-d), id (for the timeline)
     * @return array<string, mixed>  the position after, plus `applied` => {amount, penaltyPart, loanPart}.
     *                               The caller must store penaltyPart and loanPart on its payment row:
     *                               reversePayment() needs them, and cannot recompute them later.
     */
    public function apply(int $loanId, array $payment): array
    {
        $amount  = self::whole($payment, 'amount', 1);
        $paidOn  = self::paidOn($payment);
        $ref     = self::reference($payment);
        $day     = $this->day(null);
        $now     = $this->clock->now();

        $this->transaction->begin();

        try {
            $rev  = $this->revisions->next();
            $loan = $this->openLoan($loanId);

            if ($paidOn > $day) {
                throw new ServiceException('A payment cannot be dated in the future.', layer: 'service.loans.ledger');
            }
            if ($paidOn < (InstalmentStatus::dateOf($loan['given_date']) ?? '')) {
                throw new ServiceException('A payment cannot be dated before the loan was given.', layer: 'service.loans.ledger');
            }

            // Fees are brought up to today before anything is taken, so the ceiling below
            // is the amount owed today and not the amount owed as of the last run.
            $this->accrueWithin($loanId, $day, $rev, $now);

            $loan  = $this->liveLoan($loanId);
            $lines = $this->installments->forLoan($loanId);
            self::assertConsistent($loan, $lines);

            $balance          = max(0, (int) $loan['loan_balance']);
            $penaltyOutstanding = max(0, (int) $loan['penalty_charged'] - (int) $loan['penalty_paid']);
            $owed             = $penaltyOutstanding + $balance;

            if ($amount > $owed) {
                throw new ServiceException(
                    sprintf('That is more than this loan still owes. The most that can be taken today is %d UGX.', $owed),
                    layer: 'service.loans.ledger',
                    context: ['owed' => $owed, 'amount' => $amount],
                );
            }

            // The late fee is settled before any money reaches the schedule.
            $penaltyPart = min($amount, $penaltyOutstanding);
            $loanPart    = $amount - $penaltyPart;

            $allocation = PaymentAllocation::allocate($loanPart, $lines);
            if ($allocation['leftover'] !== 0) {
                // Unreachable after the ceiling and the consistency check. If it fires, the
                // ledger is broken, and a silent drop would lose money. Fail loudly.
                throw new KernelException(
                    sprintf('Ledger out of balance on loan %d: %d UGX could not be allocated.', $loanId, $allocation['leftover']),
                    layer: 'service.loans.ledger',
                );
            }

            $lines = $this->writeAllocation($loanId, $lines, $allocation['paid'], $paidOn, $rev, $now);

            $paidSoFar    = (int) $loan['paid_so_far'] + $loanPart;
            $newBalance   = max(0, (int) $loan['total_to_be_paid'] - $paidSoFar);
            $newPenaltyPaid = (int) $loan['penalty_paid'] + $penaltyPart;

            $derived = LoanStatusRule::of((string) $loan['status'], $newBalance, $lines, $day);

            $this->writeLedger($loanId, [
                'paid_so_far'       => $paidSoFar,
                'loan_balance'      => $newBalance,
                'penalty_paid'      => $newPenaltyPaid,
                'paid_installments' => $derived['paid_installments'],
                'status'            => $derived['status'],
                'days_overdue'      => $derived['days_overdue'],
                'next_due_date'     => $derived['next_due_date'],
            ], $rev, $now);

            $events = [new TimelineEvent(
                type: 'payment_received',
                at: $now,
                description: sprintf('Payment %s of %d UGX: %d to the late fee, %d to the loan', $ref, $amount, $penaltyPart, $loanPart),
                amount: $amount,
                balanceAfter: $newBalance,
            )];
            array_push($events, ...$this->statusEvents((string) $loan['status'], $derived, $newBalance, $now));

            $this->writeTimeline($loanId, $events, $rev, $now);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The payment could not be applied.');
        }

        return $this->positionOf($loanId, $day) + [
            'applied' => ['amount' => $amount, 'penaltyPart' => $penaltyPart, 'loanPart' => $loanPart],
        ];
    }

    /**
     * Take back a payment that was applied: a void, or a correction. The inverse of apply().
     *
     * Money comes back NEWEST-due first. The late fee is NOT reduced: a fee that was paid
     * becomes owed again, as v1 did, and penalty_charged is never reduced by anything here.
     *
     * @param array<string, mixed> $payment  amount, loanPart and penaltyPart, exactly as apply() returned them, and id
     * @return array<string, mixed>  the position after, plus `reversed` => {amount, penaltyPart, loanPart}
     */
    public function reverse(int $loanId, array $payment): array
    {
        $amount      = self::whole($payment, 'amount', 1);
        $loanPart    = self::whole($payment, 'loanPart', 0);
        $penaltyPart = self::whole($payment, 'penaltyPart', 0);
        $ref         = self::reference($payment);
        $day         = $this->day(null);
        $now         = $this->clock->now();

        if ($loanPart + $penaltyPart !== $amount) {
            throw new ServiceException(
                'The payment split does not add up to the amount: the loan part plus the late-fee part must equal the amount.',
                layer: 'service.loans.ledger',
            );
        }

        $this->transaction->begin();

        try {
            $rev  = $this->revisions->next();
            $loan = $this->openLoan($loanId);

            $this->accrueWithin($loanId, $day, $rev, $now);

            $loan  = $this->liveLoan($loanId);
            $lines = $this->installments->forLoan($loanId);
            self::assertConsistent($loan, $lines);

            if ($loanPart > (int) $loan['paid_so_far']) {
                throw new ServiceException(
                    'This payment cannot be reversed: it is more than the loan has recorded as paid.',
                    layer: 'service.loans.ledger',
                );
            }
            if ($penaltyPart > (int) $loan['penalty_paid']) {
                throw new ServiceException(
                    'This payment cannot be reversed: it is more than the late fee the loan has recorded as paid.',
                    layer: 'service.loans.ledger',
                );
            }

            $deallocation = PaymentAllocation::deallocate($loanPart, $lines);
            if ($deallocation['leftover'] !== 0) {
                throw new KernelException(
                    sprintf('Ledger out of balance on loan %d: %d UGX could not be taken back.', $loanId, $deallocation['leftover']),
                    layer: 'service.loans.ledger',
                );
            }

            $lines = $this->writeAllocation($loanId, $lines, $deallocation['paid'], null, $rev, $now);

            $paidSoFar    = (int) $loan['paid_so_far'] - $loanPart;
            $newBalance   = max(0, (int) $loan['total_to_be_paid'] - $paidSoFar);
            $newPenaltyPaid = (int) $loan['penalty_paid'] - $penaltyPart;

            $derived = LoanStatusRule::of((string) $loan['status'], $newBalance, $lines, $day);

            $this->writeLedger($loanId, [
                'paid_so_far'       => $paidSoFar,
                'loan_balance'      => $newBalance,
                'penalty_paid'      => $newPenaltyPaid,
                'paid_installments' => $derived['paid_installments'],
                'status'            => $derived['status'],
                'days_overdue'      => $derived['days_overdue'],
                'next_due_date'     => $derived['next_due_date'],
            ], $rev, $now);

            $events = [new TimelineEvent(
                type: 'payment_reversed',
                at: $now,
                description: sprintf('Payment %s of %d UGX reversed', $ref, $amount),
                amount: $amount,
                balanceAfter: $newBalance,
            )];
            array_push($events, ...$this->statusEvents((string) $loan['status'], $derived, $newBalance, $now));

            $this->writeTimeline($loanId, $events, $rev, $now);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The payment could not be reversed.');
        }

        return $this->positionOf($loanId, $day) + [
            'reversed' => ['amount' => $amount, 'penaltyPart' => $penaltyPart, 'loanPart' => $loanPart],
        ];
    }

    // ---- accrual -----------------------------------------------------------

    /**
     * Charge what is due as of $day, inside a transaction that already holds the lock.
     * Writes only what changed. Returns whether anything was written, so the caller can
     * roll back an empty transaction and give the revision back.
     *
     * @return array{added: int, wrote: bool}
     */
    private function accrueWithin(int $loanId, string $day, int $rev, \DateTimeImmutable $now): array
    {
        $loan = $this->liveLoan($loanId);

        if ((string) $loan['status'] === 'closed') {
            return ['added' => 0, 'wrote' => false];
        }

        $lines = $this->installments->forLoan($loanId);
        $terms = PenaltyTerms::fromRow($loan);
        $plan  = PenaltyAccrual::plan($terms, $lines, (int) $loan['penalty_charged'], $day);

        $events  = [];
        $flagged = $plan['untrustedDue'] && (int) ($loan['needs_review'] ?? 0) !== 1;

        if ($plan['added'] > 0) {
            $events[] = new TimelineEvent(
                type: 'late_penalty',
                at: $now,
                description: sprintf('Late fee of %d UGX charged', $plan['added']),
                amount: $plan['added'],
            );
        }

        if ($flagged) {
            $events[] = new TimelineEvent(
                type: 'review_flagged',
                at: $now,
                description: 'Flagged for review: the late-fee terms were written before v2 and cannot be trusted, so no fee accrues until a person checks them.',
            );
        }

        foreach ($plan['changes'] as $change) {
            $this->installments->setColumns(
                $change['id'],
                ['penalty_units' => $change['units'], 'penalty_applied' => 1],
                $rev,
                self::DEVICE,
                $this->stamp($now),
            );
        }

        $balance = max(0, (int) $loan['loan_balance']);
        $derived = LoanStatusRule::of((string) $loan['status'], $balance, $lines, $day);

        $columns = [];
        if ($plan['added'] > 0) {
            $columns['penalty_charged'] = (int) $loan['penalty_charged'] + $plan['added'];
        }
        if ($flagged) {
            $columns['needs_review'] = 1;
        }
        foreach (['status' => $derived['status'], 'days_overdue' => $derived['days_overdue'], 'next_due_date' => $derived['next_due_date']] as $column => $value) {
            if ((string) ($loan[$column] ?? '') !== (string) ($value ?? '')) {
                $columns[$column] = $value;
            }
        }

        $events = array_merge($events, $this->statusEvents((string) $loan['status'], $derived, $balance, $now));

        if ($plan['changes'] === [] && $columns === []) {
            return ['added' => 0, 'wrote' => false];
        }

        if ($columns !== []) {
            $this->writeLedger($loanId, $columns, $rev, $now);
        }
        $this->writeTimeline($loanId, $events, $rev, $now);

        return ['added' => $plan['added'], 'wrote' => true];
    }

    // ---- shared writes -----------------------------------------------------

    /**
     * Write the schedule lines a payment or reversal moved, and return the schedule as
     * it now stands in memory.
     *
     * A line's paid_date is set when it becomes fully paid, and cleared when it stops being
     * fully paid. That is what makes apply-then-reverse return every column to its prior value.
     *
     * @param  list<array<string, mixed>> $lines
     * @param  array<int, int>            $paid  new paid_amount by installment id
     * @return list<array<string, mixed>>
     */
    private function writeAllocation(int $loanId, array $lines, array $paid, ?string $paidOn, int $rev, \DateTimeImmutable $now): array
    {
        $updated = [];

        foreach ($lines as $line) {
            $id     = (int) $line['id'];
            $amount = (int) $line['amount'];
            $before = max(0, (int) $line['paid_amount']);
            $after  = $paid[$id] ?? $before;

            if ($after !== $before) {
                $wasFull = $before >= $amount;
                $isFull  = $after >= $amount;

                $paidDate = $isFull
                    ? ($wasFull ? InstalmentStatus::dateOf($line['paid_date'] ?? null) : $paidOn)
                    : null;

                $this->installments->setColumns(
                    $id,
                    ['paid_amount' => $after, 'status' => self::lineState($after, $amount), 'paid_date' => $paidDate],
                    $rev,
                    self::DEVICE,
                    $this->stamp($now),
                );

                $line['paid_amount'] = $after;
                $line['paid_date']   = $paidDate;
                $line['status']      = self::lineState($after, $amount);
            }

            $updated[] = $line;
        }

        return $updated;
    }

    /** @param array<string, mixed> $columns  ledger-owned loan columns, already validated by the caller */
    private function writeLedger(int $loanId, array $columns, int $rev, \DateTimeImmutable $now): void
    {
        $this->loans->setLedger($loanId, $columns, $rev, self::DEVICE, $this->stamp($now));
    }

    /**
     * Status-change events. Stored status is the thing a person reads on the arrears list, so
     * every change to it leaves a line in the loan's own history.
     *
     * @param array{status: string, days_overdue: ?int} $derived
     * @return list<TimelineEvent>
     */
    private function statusEvents(string $from, array $derived, int $balance, \DateTimeImmutable $at): array
    {
        $to = $derived['status'];

        if ($from === $to) {
            return [];
        }

        if ($to === 'late') {
            return [new TimelineEvent(
                type: 'became_late',
                at: $at,
                description: sprintf('Instalment overdue by %d day(s)', (int) $derived['days_overdue']),
            )];
        }

        if ($from === 'late' && $to === 'active') {
            return [new TimelineEvent(type: 'caught_up', at: $at, description: 'Loan brought current')];
        }

        if ($to === 'paid') {
            return [new TimelineEvent(type: 'loan_paid', at: $at, description: 'Loan fully paid', balanceAfter: $balance)];
        }

        return [];
    }

    /** @param list<TimelineEvent> $events */
    private function writeTimeline(int $loanId, array $events, int $rev, \DateTimeImmutable $now): void
    {
        if ($events === []) {
            return;
        }

        $actor = $this->actorId();
        $events = array_map(static fn(TimelineEvent $e): TimelineEvent => $e->by($actor), $events);

        $first = $this->ids->reserve('loan_timeline', count($events));

        $this->timeline->append($loanId, $events, $first, $rev, self::DEVICE, $this->stamp($now));
    }

    // ---- reads and guards --------------------------------------------------

    /** @return array<string, mixed> */
    private function liveLoan(int $loanId): array
    {
        return $this->loans->find($loanId) ?? throw new ServiceException(
            sprintf('Loan [%d] was not found.', $loanId),
            layer: 'service.loans.ledger',
            context: ['id' => $loanId],
        );
    }

    /** A live loan that can still take money or give money back. */
    private function openLoan(int $loanId): array
    {
        $loan = $this->liveLoan($loanId);

        if ((string) $loan['status'] === 'closed') {
            throw new ServiceException('This loan is closed, so its payments cannot change.', layer: 'service.loans.ledger');
        }

        return $loan;
    }

    /**
     * The schedule and the stored balance must agree before anything is allocated against them.
     * A loan that disagrees is refused, not guessed at.
     *
     * @param array<string, mixed>        $loan
     * @param list<array<string, mixed>>  $lines
     */
    private static function assertConsistent(array $loan, array $lines): void
    {
        $outstanding = 0;
        foreach ($lines as $line) {
            $outstanding += max(0, (int) $line['amount'] - max(0, (int) $line['paid_amount']));
        }

        if ($outstanding !== max(0, (int) $loan['loan_balance'])) {
            throw new ServiceException(
                'The schedule and the stored balance disagree on this loan, so no payment can be taken until it has been reviewed.',
                layer: 'service.loans.ledger',
                context: ['schedule' => $outstanding, 'balance' => (int) $loan['loan_balance']],
            );
        }
    }

    /** @return array<string, mixed> */
    private function positionOf(int $loanId, string $day): array
    {
        $loan = $this->liveLoan($loanId);

        return RepaymentPosition::of($loan, $this->installments->forLoan($loanId), $day);
    }

    /** `asOf`, or today. A day in the future is refused: a fee is only ever charged for a day that has happened. */
    private function day(?string $asOf): string
    {
        $today = $this->clock->now()->format('Y-m-d');

        if ($asOf === null || $asOf === '') {
            return $today;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
        if ($date === false || $date->format('Y-m-d') !== $asOf) {
            throw new ServiceException('as_of must be a date as YYYY-MM-DD.', layer: 'service.loans.ledger');
        }
        if ($asOf > $today) {
            throw new ServiceException('Late fees cannot be charged for a day that has not happened yet.', layer: 'service.loans.ledger');
        }

        return $asOf;
    }

    /**
     * A money field: a whole number, never a float, and at least $min. A float is refused
     * rather than truncated, because truncating 1000.5 to 1000 would silently lose half a shilling.
     *
     * @param array<string, mixed> $in
     */
    private static function whole(array $in, string $key, int $min): int
    {
        $value = $in[$key] ?? null;

        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $n = (int) $value;
        } else {
            throw new ServiceException($key . ' must be a whole number of UGX.', layer: 'service.loans.ledger', context: ['field' => $key]);
        }

        if ($n < $min) {
            throw new ServiceException(
                $min === 0 ? $key . ' cannot be negative.' : $key . ' must be more than zero.',
                layer: 'service.loans.ledger',
                context: ['field' => $key],
            );
        }

        return $n;
    }

    /** @param array<string, mixed> $in */
    private static function paidOn(array $in): string
    {
        $value = $in['paidOn'] ?? null;
        $date  = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new ServiceException('paidOn must be a date as YYYY-MM-DD.', layer: 'service.loans.ledger');
        }

        return $value;
    }

    /** @param array<string, mixed> $in */
    private static function reference(array $in): string
    {
        $id = $in['id'] ?? null;

        return (is_int($id) || (is_string($id) && $id !== '')) ? (string) $id : 'received';
    }

    private static function lineState(int $paid, int $amount): string
    {
        return $paid >= $amount ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
    }

    private function stamp(\DateTimeImmutable $now): string
    {
        return $now->format('Y-m-d H:i:s');
    }

    private function actorId(): ?int
    {
        $user = $this->identity->userId;

        return $this->identity->isGuest() || !ctype_digit($user) ? null : (int) $user;
    }

    /**
     * Refusals and invariant failures keep their own layer and status. Anything the
     * repository or the kernel raised is passed up as it is, so a broken ledger is a 500, not a 422.
     */
    private function wrap(\Throwable $e, string $fallback): \Throwable
    {
        if ($e instanceof ServiceException || $e instanceof KernelException || $e instanceof RepositoryException) {
            return $e;
        }
        if ($e instanceof \DomainException) {
            return new ServiceException($e->getMessage(), layer: 'service.loans.ledger', previous: $e);
        }

        return new ServiceException($fallback, layer: 'service.loans.ledger', previous: $e);
    }
}
