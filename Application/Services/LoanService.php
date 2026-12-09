<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanLoans\Domain\ValueObjects\LoanStatus;
use Plugins\LoanLoans\API\Contracts\LoanServiceContract;
use Plugins\LoanLoans\Domain\Entities\Loan;
use Plugins\LoanLoans\Domain\Services\InstalmentStatus;
use Plugins\LoanLoans\Domain\Services\RepaymentPosition;
use Plugins\LoanLoans\Domain\Services\LoanPlanner;
use Plugins\LoanLoans\Application\Services\LoanQuoteInput;
use Plugins\LoanLoans\Infrastructure\Persistence\LegacyIdAllocator;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanInstallmentRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanTimelineRepository;
use Plugins\LoanSync\API\Contracts\SyncRevisionContract;

/**
 * The loans workflow: give a loan, change it, move it through its lifecycle,
 * tombstone it.
 *
 * Every write follows one shape: begin, reserve the revision INSIDE the
 * transaction, write the rows under that revision, commit. A row written
 * without a rev never reaches a handset, so this is not optional.
 *
 * The ledger is not read or written here. `loan_payments` belongs to another
 * module, and the balance figures returned are as stored on the loan row.
 */
final class LoanService implements LoanServiceContract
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
        private readonly LoanLedger $ledger,
    ) {
    }

    public function list(array $filters): array
    {
        $f = LoanInput::filters($filters);
        [$from, $to] = LoanInput::window($f['from'], $f['to'], $f['period'], $this->businessToday());

        $result = $this->loans->search(
            [
                'statuses'         => $f['statuses'],
                'branch_id'        => $f['branch_id'],
                'field_officer_id' => $f['field_officer_id'],
                'customer_id'      => $f['customer_id'],
                'overdue'          => $f['overdue'],
                'q'                => $f['q'],
                'from'             => $from,
                'to'               => $to,
            ],
            $this->clock->now()->format('Y-m-d'),
            $f['per_page'],
            ($f['page'] - 1) * $f['per_page'],
        );

        return [
            'data'     => array_map(self::present(...), $result['rows']),
            'page'     => $f['page'],
            'per_page' => $f['per_page'],
            'total'    => $result['total'],
        ];
    }

    /** The business keeps its calendar in Kampala; "today" and "this month" are its days. */
    private function businessToday(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Kampala'))->format('Y-m-d');
    }

    public function show(int $id): array
    {
        return $this->detail($id, $this->requireLive($id));
    }

    public function installments(int $loanId): array
    {
        $this->requireLive($loanId);
        $today = $this->today();

        return array_map(
            fn(array $row): array => self::presentInstalment($row, $today),
            $this->installments->forLoan($loanId),
        );
    }

    public function timeline(int $loanId): array
    {
        $this->requireLive($loanId);

        // Stored oldest first; the screen reads newest first.
        return array_map(
            self::presentTimelineEvent(...),
            array_reverse($this->timeline->forLoan($loanId)),
        );
    }

    public function position(int $loanId): array
    {
        $loan = $this->requireLive($loanId);

        return RepaymentPosition::of($loan, $this->installments->forLoan($loanId), $this->today());
    }

    public function eligibility(array $input): array
    {
        $customerId = LoanInput::int($input, 'customer_id');
        $amount     = LoanInput::optionalInt($input, 'amount');

        if ($amount !== null && $amount <= 0) {
            throw new ServiceException('amount must be a positive whole number.', layer: 'service.loans');
        }

        $open = $this->loans->findOpenForCustomer($customerId);

        return [
            'customerId' => $customerId,
            'amount'     => $amount,
            'canBorrow'  => $open === null,
            'openLoan'   => $open === null ? null : self::present($open),
            'reason'     => $open === null
                ? null
                : sprintf(
                    'This customer is still paying loan %s. They can only take a new loan once this one is fully paid.',
                    (string) $open['loan_number'],
                ),
            // This module cannot see the cash drawer, so a `true` above is the
            // loan-side verdict only. The disbursement check happens where the
            // cash is held. Stated in the payload so no screen mistakes it.
            'cashChecked' => false,
        ];
    }

    public function quote(array $input): array
    {
        // Reads nothing and writes nothing: no transaction, no revision, no id.
        $in = LoanQuoteInput::parse($input);

        try {
            ['terms' => $terms, 'schedule' => $schedule] = LoanPlanner::plan(
                loanAmount: $in['loan_amount'],
                interestRate: $in['interest_rate'],
                paymentType: $in['payment_type'],
                numberOfPayments: $in['number_of_payments'],
                givenDate: $in['given_date'],
                officeCharge: $in['office_charge'],
                totalToBePaid: $in['total_to_be_paid'],
            );
        } catch (\DomainException $e) {
            throw new ServiceException($e->getMessage(), layer: 'service.loans', previous: $e);
        }

        return [
            'loan_amount'        => $terms->loanAmount,
            'office_charge'      => $terms->officeCharge,
            'amount_given'       => $terms->amountGiven(),
            'interest_rate'      => $terms->interestRate,
            'interest'           => $terms->totalToBePaid - $terms->loanAmount,
            'total_to_be_paid'   => $terms->totalToBePaid,
            'payment_type'       => $terms->paymentType->value,
            'number_of_payments' => $terms->numberOfPayments,
            'given_date'         => $terms->givenDate->format('Y-m-d'),
            'first_due_date'     => $schedule[0]->dueDate->format('Y-m-d'),
            'due_date'           => $schedule[array_key_last($schedule)]->dueDate->format('Y-m-d'),
            'schedule'           => array_map(
                static fn($plan): array => [
                    'installment_number' => $plan->number,
                    'due_date'           => $plan->dueDate->format('Y-m-d'),
                    'amount'             => $plan->amount,
                ],
                $schedule,
            ),
        ];
    }

    public function create(array $input): array
    {
        $in  = LoanInput::create($input);
        $now = $this->clock->now();

        if ($in['loan_number'] !== null && $this->loans->findByNumber($in['loan_number']) !== null) {
            throw new ServiceException('That loan number is already in use.', layer: 'service.loans');
        }

        // The domain checks what the terms mean; the value objects refuse
        // impossible figures before anything is written.
        try {
            // The same planner the quote uses: the figures shown before the loan
            // is given are the figures it is written with.
            ['terms' => $terms, 'schedule' => $schedule] = LoanPlanner::plan(
                loanAmount: $in['loan_amount'],
                interestRate: $in['interest_rate'],
                paymentType: $in['payment_type'],
                numberOfPayments: $in['number_of_payments'],
                givenDate: $in['given_date'],
                officeCharge: $in['office_charge'],
                totalToBePaid: $in['total_to_be_paid'],
            );
        } catch (\DomainException $e) {
            throw new ServiceException($e->getMessage(), layer: 'service.loans', previous: $e);
        }

        $this->transaction->begin();

        try {
            // THE REVISION LOCK IS TAKEN FIRST, AND THE ID IS MINTED UNDER IT.
            //
            // `reserve()` is MAX(id) + 1. Read before the lock, two concurrent
            // web creations see the same MAX and mint the same id; the loser
            // dies on a primary-key violation and the operator sees a failure
            // for a loan that was perfectly valid. Taking the revision row's
            // lock first serialises every writer on this tenant, which is what
            // makes MAX + 1 safe to use at all.
            $rev = $this->revisions->next();

            $id     = $this->ids->reserve('loans');
            // The PRINTED number is derived from the id's offset inside the
            // server's own shard, not from the raw id. A raw id is now twelve
            // digits (shard 999_999 plus a counter), which neither fits the
            // LN-16-000123 format the business already prints nor means
            // anything to a person reading it.
            //
            // A device mints its own loan_number offline, so the server only
            // ever generates one for a web-created loan — and within the
            // server's window the offset is a plain 1, 2, 3.
            $sequence = $id - LegacyIdAllocator::serverFloor() + 1;
            $number   = $in['loan_number'] ?? sprintf('LN-%02d-%06d', $in['branch_id'] ?? 0, $sequence);

            $loan = Loan::originate(
                id: $id,
                loanNumber: $number,
                customerId: $in['customer_id'],
                customerName: $in['customer_name'],
                branchId: $in['branch_id'],
                terms: $terms,
                schedule: $schedule,
                details: $in['details'],
                at: $now,
            );

            $this->loans->insert($loan->toRow(), $rev, self::DEVICE, $this->stamp($now));

            $firstInstallment = $this->ids->reserve('loan_installments', count($schedule));
            foreach ($schedule as $offset => $plan) {
                $this->installments->insert([
                    'id'                 => $firstInstallment + $offset,
                    'loan_id'            => $id,
                    'installment_number' => $plan->number,
                    'due_date'           => $plan->dueDate->format('Y-m-d'),
                    'amount'             => $plan->amount,
                    'paid_amount'        => 0,
                    'status'             => 'unpaid',
                    'paid_date'          => null,
                    'penalty_applied'    => 0,
                ], $rev, self::DEVICE, $this->stamp($now));
            }

            $this->writeTimeline($id, $loan->releaseEvents($this->actorId()), $rev, $now);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The loan could not be given.');
        }

        return $this->show($id);
    }

    public function update(int $id, array $changes): array
    {
        if ($changes === []) {
            return $this->show($id);
        }

        return $this->mutate($id, static fn(Loan $loan, \DateTimeImmutable $now) => $loan->amend($changes, $now));
    }

    public function markLate(int $id): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->markLate($now));
    }

    public function cure(int $id): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->cure($now));
    }

    public function markPaid(int $id): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->markPaid($now));
    }

    public function close(int $id): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->close($now));
    }

    public function flagForReview(int $id, string $reason): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->flagForReview($reason, $now));
    }

    public function clearReview(int $id, string $note): array
    {
        return $this->mutate($id, fn(Loan $loan, \DateTimeImmutable $now) => $loan->clearReview($note, $now));
    }

    public function delete(int $id): void
    {
        $now = $this->clock->now();

        $this->transaction->begin();

        try {
            $row = $this->loans->find($id) ?? throw $this->notFound($id);
            Loan::reconstitute($row)->assertDeletable();

            $rev = $this->revisions->next();
            $stamp = $this->stamp($now);

            $this->loans->tombstone($id, $rev, self::DEVICE, $stamp);
            $this->installments->tombstoneForLoan($id, $rev, self::DEVICE, $stamp);
            $this->timeline->tombstoneForLoan($id, $rev, self::DEVICE, $stamp);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The loan could not be deleted.');
        }
    }

    /**
     * Load a live loan, apply one domain action, write it under a fresh rev,
     * and return it. The read happens inside the transaction so the write is
     * judged against the row that is actually there.
     *
     * @param callable(Loan, \DateTimeImmutable): void $action
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    private function mutate(int $id, callable $action): array
    {
        $now = $this->clock->now();

        $this->transaction->begin();

        try {
            $loan = Loan::reconstitute($this->loans->find($id) ?? throw $this->notFound($id));

            $action($loan, $now);

            $events = $loan->releaseEvents($this->actorId());
            $rev    = $this->revisions->next();

            $this->loans->update($id, $loan->toRow(), $rev, self::DEVICE, $this->stamp($now));
            $this->writeTimeline($id, $events, $rev, $now);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw $this->wrap($e, 'The loan could not be changed.');
        }

        return $this->show($id);
    }

    /** @param list<\Plugins\LoanLoans\Domain\ValueObjects\TimelineEvent> $events */
    private function writeTimeline(int $loanId, array $events, int $rev, \DateTimeImmutable $now): void
    {
        if ($events === []) {
            return;
        }

        $first = $this->ids->reserve('loan_timeline', count($events));

        $this->timeline->append($loanId, $events, $first, $rev, self::DEVICE, $this->stamp($now));
    }

    /** @return array<string, mixed> */
    private function requireLive(int $id): array
    {
        return $this->loans->find($id) ?? throw $this->notFound($id);
    }

    /**
     * @param  array<string, mixed> $row
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    private function detail(int $id, array $row): array
    {
        return [
            'loan'     => self::present($row),
            'schedule' => array_map(self::present(...), $this->installments->forLoan($id)),
            'timeline' => array_map(self::present(...), $this->timeline->forLoan($id)),
        ];
    }

    /**
     * Decode the JSON columns so the API returns structure, not a string that
     * must be parsed again on the other side.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        foreach (['security', 'signatures', 'office_charge_config', 'late_penalty_config'] as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = json_decode($row[$column], true);
            }
        }

        return $row;
    }

    private function today(): string
    {
        return $this->clock->now()->format('Y-m-d');
    }

    /**
     * One schedule line as the screen reads it. The status is DERIVED here, not
     * copied from the stored column (see InstalmentStatus).
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function presentInstalment(array $row, string $today): array
    {
        $amount = (int) $row['amount'];
        $paid   = max(0, (int) $row['paid_amount']);
        $due    = InstalmentStatus::dateOf($row['due_date']) ?? '';

        return [
            'id'                => (int) $row['id'],
            'loanId'            => (int) $row['loan_id'],
            'installmentNumber' => (int) $row['installment_number'],
            'dueDate'           => $due,
            'amount'            => $amount,
            'status'            => InstalmentStatus::of($amount, $paid, $due, $today),
            'paidDate'          => InstalmentStatus::dateOf($row['paid_date'] ?? null),
            'paidAmount'        => $paid,
            'leftToPay'         => max(0, $amount - $paid),
        ];
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function presentTimelineEvent(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'loanId'       => (int) $row['loan_id'],
            'eventType'    => (string) $row['event_type'],
            'eventDate'    => (string) $row['event_date'],
            'description'  => (string) $row['description'],
            'amount'       => $row['amount'] === null ? null : (int) $row['amount'],
            'balanceAfter' => $row['balance_after'] === null ? null : (int) $row['balance_after'],
        ];
    }

    private function notFound(int $id): ServiceException
    {
        return new ServiceException(sprintf('Loan [%d] was not found.', $id), layer: 'service.loans', context: ['id' => $id]);
    }

    private function wrap(\Throwable $e, string $fallback): ServiceException
    {
        if ($e instanceof ServiceException) {
            return $e;
        }
        if ($e instanceof \DomainException) {
            return new ServiceException($e->getMessage(), layer: 'service.loans', previous: $e);
        }

        return new ServiceException($fallback, layer: 'service.loans', previous: $e);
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

    public function accruePenalties(int $loanId, ?string $asOf = null): array
    {
        return $this->ledger->accrue($loanId, $asOf);
    }

    public function applyPayment(int $loanId, array $payment): array
    {
        return $this->ledger->apply($loanId, $payment);
    }

    public function reversePayment(int $loanId, array $payment): array
    {
        return $this->ledger->reverse($loanId, $payment);
    }

    /**
     * The `loans.status` value that means "in arrears". The status is now derived
     * from the schedule (LoanStatusRule) whenever the ledger writes, so this is the
     * value the arrears list is correct to filter on, as of the last ledger write.
     */
    public function arrearsStatus(): string
    {
        return LoanStatus::Late->value;
    }
}