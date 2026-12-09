<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Entities;

use Plugins\LoanLoans\Domain\ValueObjects\InstallmentPlan;
use Plugins\LoanLoans\Domain\ValueObjects\LoanStatus;
use Plugins\LoanLoans\Domain\ValueObjects\LoanTerms;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyCadence;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyTerms;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyType;
use Plugins\LoanLoans\Domain\ValueObjects\TimelineEvent;

/**
 * A loan, as the agreement and its schedule define it.
 *
 * WHAT THIS ENTITY OWNS
 * ---------------------
 *  - the agreed terms (principal, total, rate, payment type, count, dates),
 *    fixed at origination;
 *  - the lifecycle status, moved only by the methods below, each of which
 *    refuses an illegal move with a \DomainException;
 *  - the review flag a human clears;
 *  - the loan's own timeline, as events the caller persists append-only.
 *
 * WHAT THIS ENTITY DELIBERATELY DOES NOT DO
 * -----------------------------------------
 * The balance fields — paid_so_far, loan_balance, paid_installments,
 * penalty_charged, penalty_paid — are DERIVED FROM THE PAYMENT LEDGER
 * (loan_payments), which another module owns. This entity only reads them as
 * they stand on the row. It never recomputes what a customer owes from the
 * schedule and never re-runs payment allocation: a device already split each
 * payment and printed the split on a receipt the customer is holding. Where the
 * ledger and the schedule disagree, the reconciler sets needs_review, and a
 * person clears it. The comparisons in markPaid() and deletion read those stored
 * figures; they do not derive new ones.
 */
final class Loan
{
    /** Changeable after the loan is given. Anything else is part of the agreement. */
    private const array AMENDABLE = [
        'customer_name', 'branch_id', 'field_officer_id', 'field_officer_name',
        'loan_product', 'loan_purpose', 'notes', 'security',
        'agreement_uploaded', 'agreement_path', 'signatures',
    ];

    /** What origination accepts beyond the typed terms. */
    private const array ON_CREATE = [
        'field_officer_id', 'field_officer_name', 'given_by',
        'loan_product', 'loan_purpose', 'notes', 'security',
        'office_charge_config', 'penalty',
        'agreement_uploaded', 'agreement_path', 'signatures',
        // Was this loan LENT by this business, or only written down as
        // already owed? An owner joining the product enters their existing
        // paper book so clients' balances are right, and that entry must not
        // claim the business paid the money out. An imported loan is excluded
        // from every CASH report and included in every BALANCE one.
        'imported',
    ];

    private const string DATE      = 'Y-m-d';
    private const string TIMESTAMP = 'Y-m-d H:i:s';

    /** @var list<TimelineEvent> */
    private array $events = [];

    /**
     * @param array<string, mixed> $details  descriptive and charge columns, see originate()
     */
    private function __construct(
        public readonly int $id,
        public readonly string $loanNumber,
        public readonly int $customerId,
        private string $customerName,
        private ?int $branchId,
        public readonly int $loanAmount,
        public readonly int $totalToBePaid,
        private readonly string $interestRate,
        private readonly PaymentType $paymentType,
        private readonly int $numberOfPayments,
        private LoanStatus $status,
        private readonly string $givenDate,
        private readonly string $dueDate,
        private readonly ?string $nextDueDate,
        private readonly int $paidSoFar,
        private readonly int $loanBalance,
        private readonly int $paidInstallments,
        private readonly int $penaltyCharged,
        private readonly int $penaltyPaid,
        private ?int $fieldOfficerId,
        private ?string $fieldOfficerName,
        private readonly ?string $givenBy,
        private bool $needsReview,
        private array $details,
    ) {
    }

    /**
     * Originate a new loan from validated terms and the plan built for them.
     *
     * The schedule is checked against the terms here, not trusted: the count must
     * match, the instalments must sum to the total EXACTLY, and due dates must run
     * forward from the given date. A plan that fails any of these is not a plan.
     *
     * @param list<InstallmentPlan> $schedule
     * @param array<string, mixed>  $details  optional: see ON_CREATE
     */
    public static function originate(
        int $id,
        string $loanNumber,
        int $customerId,
        string $customerName,
        ?int $branchId,
        LoanTerms $terms,
        array $schedule,
        array $details,
        \DateTimeImmutable $at,
    ): self {
        if (trim($loanNumber) === '') {
            throw new \DomainException('A loan needs a loan number.');
        }
        if (trim($customerName) === '') {
            throw new \DomainException('A loan needs the customer\'s name, as it will appear on receipts.');
        }
        if ($customerId < 1) {
            throw new \DomainException('A loan needs a customer.');
        }

        self::assertSchedule($schedule, $terms);

        $unknown = array_diff(array_keys($details), self::ON_CREATE);
        if ($unknown !== []) {
            throw new \DomainException('Not accepted when a loan is given: ' . implode(', ', $unknown) . '.');
        }

        // The penalty is validated as a whole, here, and stored as typed columns. The
        // stored number's meaning follows from `penalty_type` and nothing else.
        $p = $details['penalty'] ?? ['type' => 'fixed', 'value' => 0, 'cadence' => 'once', 'grace_days' => 0, 'cap' => null];
        $penalty = PenaltyTerms::v2(
            PenaltyType::from((string) $p['type']),
            (int) $p['value'],
            PenaltyCadence::from((string) $p['cadence']),
            (int) $p['grace_days'],
            $p['cap'] === null ? null : (int) $p['cap'],
        );

        $given = $terms->givenDate->format(self::DATE);
        $first = $schedule[0];
        $last  = $schedule[array_key_last($schedule)];

        $loan = new self(
            id: $id,
            loanNumber: trim($loanNumber),
            customerId: $customerId,
            customerName: trim($customerName),
            branchId: $branchId,
            loanAmount: $terms->loanAmount,
            totalToBePaid: $terms->totalToBePaid,
            interestRate: $terms->interestRate,
            paymentType: $terms->paymentType,
            numberOfPayments: $terms->numberOfPayments,
            status: LoanStatus::Active,
            givenDate: $given,
            dueDate: $last->dueDate->format(self::DATE),
            // The first instalment is the next thing due. This is the plan's view on
            // the day the loan is written; the ledger moves it from here.
            nextDueDate: $first->dueDate->format(self::DATE),
            // Nothing has been paid when a loan is written, so the stored figures
            // start at zero and the full total is what is owed. This is the initial
            // state of the row, not a calculation from payments.
            paidSoFar: 0,
            loanBalance: $terms->totalToBePaid,
            paidInstallments: 0,
            penaltyCharged: 0,
            penaltyPaid: 0,
            fieldOfficerId: self::optionalInt($details['field_officer_id'] ?? null),
            fieldOfficerName: self::optionalString($details['field_officer_name'] ?? null),
            givenBy: self::optionalString($details['given_by'] ?? null),
            needsReview: false,
            details: [
                'amount_given'           => $terms->amountGiven(),
                'next_installment_amount' => $first->amount,
                'days_overdue'           => null,
                'office_charge'          => $terms->officeCharge,
                'office_charge_config'   => $details['office_charge_config'] ?? null,
                'penalty_columns'        => $penalty->toColumns() + [
                    'late_payment_penalty' => $penalty->value,
                    'late_penalty_config'  => self::encode($penalty->compatConfig()),
                ],
                'loan_product'           => self::optionalString($details['loan_product'] ?? null),
                'loan_purpose'           => self::optionalString($details['loan_purpose'] ?? null),
                'notes'                  => self::optionalString($details['notes'] ?? null),
                'security'               => $details['security'] ?? null,
                'agreement_uploaded'     => (bool) ($details['agreement_uploaded'] ?? false),
                'agreement_path'         => self::optionalString($details['agreement_path'] ?? null),
                'signatures'             => $details['signatures'] ?? null,
                // Defaults FALSE, which is the safe direction: an import
                // wrongly recorded as real money shows up as a one-day spike
                // somebody notices, while a real disbursement wrongly marked
                // imported would silently vanish from the cash reports.
                'imported'               => (bool) ($details['imported'] ?? false),
            ],
        );

        $loan->record(
            'loan_given',
            sprintf('Loan %s given to %s', $loan->loanNumber, $loan->customerName),
            $terms->amountGiven(),
            $at,
        );

        return $loan;
    }

    /**
     * Rebuild from a stored row. No events are recorded: nothing happened.
     *
     * @param array<string, mixed> $row
     */
    public static function reconstitute(array $row): self
    {
        $details = [
            'amount_given'            => (int) ($row['amount_given'] ?? 0),
            'next_installment_amount' => self::optionalInt($row['next_installment_amount'] ?? null),
            'days_overdue'            => self::optionalInt($row['days_overdue'] ?? null),
            'office_charge'           => (int) ($row['office_charge'] ?? 0),
            'office_charge_config'    => self::decode($row['office_charge_config'] ?? null),
            // Carried through exactly as stored. A version-1 row keeps its legacy
            // pair, and amending it must never rewrite the fee terms it was given.
            'penalty_columns'         => [
                'penalty_terms_version' => (int) ($row['penalty_terms_version'] ?? 1),
                'late_payment_penalty'  => (int) ($row['late_payment_penalty'] ?? 0),
                'late_penalty_config'   => isset($row['late_penalty_config']) && $row['late_penalty_config'] !== ''
                    ? (is_string($row['late_penalty_config']) ? $row['late_penalty_config'] : self::encode($row['late_penalty_config']))
                    : null,
                'penalty_type'          => self::optionalString($row['penalty_type'] ?? null),
                'penalty_cadence'       => self::optionalString($row['penalty_cadence'] ?? null),
                'penalty_grace_days'    => self::optionalInt($row['penalty_grace_days'] ?? null),
                'penalty_cap'           => self::optionalInt($row['penalty_cap'] ?? null),
            ],
            'loan_product'            => self::optionalString($row['loan_product'] ?? null),
            'loan_purpose'            => self::optionalString($row['loan_purpose'] ?? null),
            'notes'                   => self::optionalString($row['notes'] ?? null),
            'security'                => self::decode($row['security'] ?? null),
            'agreement_uploaded'      => (bool) ($row['agreement_uploaded'] ?? false),
            'agreement_path'          => self::optionalString($row['agreement_path'] ?? null),
            'signatures'              => self::decode($row['signatures'] ?? null),
            // MUST be carried through hydration. `toRow()` writes every column
            // from `$details`, so a key missing here is written back as its
            // default — and the default is false. Omitting it would make any
            // EDIT of an imported loan silently reclassify it as real money
            // lent that day, putting a historical book into the cash reports
            // one loan at a time, with nothing to show which.
            'imported'                => (bool) ($row['imported'] ?? false),
        ];

        return new self(
            id: (int) $row['id'],
            loanNumber: (string) $row['loan_number'],
            customerId: (int) $row['customer_id'],
            customerName: (string) $row['customer_name'],
            branchId: self::optionalInt($row['branch_id'] ?? null),
            loanAmount: (int) $row['loan_amount'],
            totalToBePaid: (int) $row['total_to_be_paid'],
            interestRate: (string) $row['interest_rate'],
            paymentType: PaymentType::from((string) $row['payment_type']),
            numberOfPayments: (int) $row['number_of_payments'],
            status: LoanStatus::from((string) $row['status']),
            givenDate: substr((string) $row['given_date'], 0, 10),
            dueDate: substr((string) $row['due_date'], 0, 10),
            nextDueDate: isset($row['next_due_date']) ? substr((string) $row['next_due_date'], 0, 10) : null,
            paidSoFar: (int) ($row['paid_so_far'] ?? 0),
            loanBalance: (int) ($row['loan_balance'] ?? 0),
            paidInstallments: (int) ($row['paid_installments'] ?? 0),
            penaltyCharged: (int) ($row['penalty_charged'] ?? 0),
            penaltyPaid: (int) ($row['penalty_paid'] ?? 0),
            fieldOfficerId: self::optionalInt($row['field_officer_id'] ?? null),
            fieldOfficerName: self::optionalString($row['field_officer_name'] ?? null),
            givenBy: self::optionalString($row['given_by'] ?? null),
            needsReview: (bool) ($row['needs_review'] ?? false),
            details: $details,
        );
    }

    /**
     * The row as the table stores it, minus the sync columns (rev, device_id,
     * timestamps, tombstone), which the repository owns.
     *
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return [
            'id'                      => $this->id,
            'loan_number'             => $this->loanNumber,
            'customer_id'             => $this->customerId,
            'customer_name'           => $this->customerName,
            'branch_id'               => $this->branchId,
            'loan_amount'             => $this->loanAmount,
            'amount_given'            => $this->details['amount_given'],
            'total_to_be_paid'        => $this->totalToBePaid,
            'paid_so_far'             => $this->paidSoFar,
            'loan_balance'            => $this->loanBalance,
            'interest_rate'           => $this->interestRate,
            'payment_type'            => $this->paymentType->value,
            'number_of_payments'      => $this->numberOfPayments,
            'paid_installments'       => $this->paidInstallments,
            'next_installment_amount' => $this->details['next_installment_amount'],
            'status'                  => $this->status->value,
            'given_date'              => $this->givenDate,
            'due_date'                => $this->dueDate,
            'next_due_date'           => $this->nextDueDate,
            'days_overdue'            => $this->details['days_overdue'],
            'office_charge'           => $this->details['office_charge'],
            'office_charge_config'    => self::encode($this->details['office_charge_config']),
            ...$this->details['penalty_columns'],
            'penalty_charged'         => $this->penaltyCharged,
            'penalty_paid'            => $this->penaltyPaid,
            'field_officer_id'        => $this->fieldOfficerId,
            'field_officer_name'      => $this->fieldOfficerName,
            'given_by'                => $this->givenBy,
            'loan_product'            => $this->details['loan_product'],
            'loan_purpose'            => $this->details['loan_purpose'],
            'notes'                   => $this->details['notes'],
            'security'                => self::encode($this->details['security']),
            'agreement_uploaded'      => $this->details['agreement_uploaded'] ? 1 : 0,
            'agreement_path'          => $this->details['agreement_path'],
            'signatures'              => self::encode($this->details['signatures']),
            'needs_review'            => $this->needsReview ? 1 : 0,
            // Written as 1/0 like every other boolean on this row: SQLite has
            // no boolean type and SQL Server will not accept PHP's `true`.
            'imported'                => ($this->details['imported'] ?? false) ? 1 : 0,
        ];
    }

    /**
     * Hand over the events recorded since the last call, and forget them. The
     * caller persists them in the same transaction as the change they describe.
     *
     * @return list<TimelineEvent>
     */
    public function releaseEvents(?int $actorId): array
    {
        $events       = array_map(static fn(TimelineEvent $e): TimelineEvent => $e->by($actorId), $this->events);
        $this->events = [];

        return $events;
    }

    // ---- lifecycle ---------------------------------------------------------

    /** An instalment fell due and was not paid. Only meaningful once it is actually past due. */
    public function markLate(\DateTimeImmutable $asOf): void
    {
        $this->assertMove(LoanStatus::Late);

        if ($this->nextDueDate === null || $this->nextDueDate >= $asOf->format(self::DATE)) {
            throw new \DomainException('The next instalment is not yet overdue.');
        }

        $days = (int) (new \DateTimeImmutable($this->nextDueDate))->diff($asOf)->days;

        $this->status = LoanStatus::Late;
        $this->details['days_overdue'] = $days;

        $this->record('became_late', sprintf('Instalment overdue by %d day(s)', $days), null, $asOf);
    }

    /** Caught up: the next instalment is no longer overdue. */
    public function cure(\DateTimeImmutable $asOf): void
    {
        $this->assertMove(LoanStatus::Active);

        if ($this->nextDueDate !== null && $this->nextDueDate < $asOf->format(self::DATE)) {
            throw new \DomainException('The next instalment is still overdue, so the loan cannot be brought current.');
        }

        $this->status = LoanStatus::Active;
        $this->details['days_overdue'] = null;

        $this->record('caught_up', 'Loan brought current', null, $asOf);
    }

    /**
     * The file is settled. Refused unless the STORED balance and penalties say so.
     * The ledger owns those figures; this reads them, it does not recompute them.
     */
    public function markPaid(\DateTimeImmutable $asOf): void
    {
        $this->assertMove(LoanStatus::Paid);

        if ($this->loanBalance !== 0) {
            throw new \DomainException(sprintf('The loan still has a balance of %d UGX.', $this->loanBalance));
        }
        if ($this->penaltyPaid < $this->penaltyCharged) {
            throw new \DomainException('Penalties are still outstanding on this loan.');
        }

        $this->status = LoanStatus::Paid;
        $this->details['days_overdue'] = null;

        $this->record('loan_paid', 'Loan fully paid', null, $asOf);
    }

    /** Archive a settled file. Only a paid loan can be closed. */
    public function close(\DateTimeImmutable $asOf): void
    {
        $this->assertMove(LoanStatus::Closed);

        $this->status = LoanStatus::Closed;

        $this->record('loan_closed', 'File closed', null, $asOf);
    }

    // ---- review ------------------------------------------------------------

    /** The ledger and the schedule disagree. A person must look. */
    public function flagForReview(string $reason, \DateTimeImmutable $at): void
    {
        if ($this->needsReview) {
            throw new \DomainException('This loan is already flagged for review.');
        }
        if (trim($reason) === '') {
            throw new \DomainException('A review flag needs a reason.');
        }

        $this->needsReview = true;

        $this->record('review_flagged', 'Flagged for review: ' . trim($reason), null, $at);
    }

    /** A person has looked and says the loan is right as it stands. */
    public function clearReview(string $note, \DateTimeImmutable $at): void
    {
        if (!$this->needsReview) {
            throw new \DomainException('This loan is not flagged for review.');
        }
        if (trim($note) === '') {
            throw new \DomainException('Clearing a review needs a note saying what was checked.');
        }

        $this->needsReview = false;

        $this->record('review_cleared', 'Review cleared: ' . trim($note), null, $at);
    }

    // ---- editing -----------------------------------------------------------

    /**
     * Change the details that are allowed to move after a loan is given: who
     * collects it, the branch, the paperwork. Terms, dates and the schedule are
     * part of the agreement and are refused here — changing them is a new loan.
     *
     * @param array<string, mixed> $changes
     */
    public function amend(array $changes, \DateTimeImmutable $at): void
    {
        if ($this->status === LoanStatus::Closed) {
            throw new \DomainException('A closed loan cannot be changed.');
        }

        $refused = array_diff(array_keys($changes), self::AMENDABLE);
        if ($refused !== []) {
            throw new \DomainException(
                'Fixed when the loan was given, and cannot be changed: ' . implode(', ', $refused) . '.',
            );
        }
        if ($changes === []) {
            return;
        }

        foreach ($changes as $key => $value) {
            match ($key) {
                'customer_name'     => $this->customerName = self::requiredString($value, 'customer_name'),
                'branch_id'         => $this->branchId = self::optionalInt($value),
                'field_officer_id'  => $this->fieldOfficerId = self::optionalInt($value),
                'field_officer_name'=> $this->fieldOfficerName = self::optionalString($value),
                'agreement_uploaded'=> $this->details['agreement_uploaded'] = (bool) $value,
                'agreement_path'    => $this->details['agreement_path'] = self::optionalString($value),
                'loan_product'      => $this->details['loan_product'] = self::optionalString($value),
                'loan_purpose'      => $this->details['loan_purpose'] = self::optionalString($value),
                'notes'             => $this->details['notes'] = self::optionalString($value),
                'security'          => $this->details['security'] = $value,
                'signatures'        => $this->details['signatures'] = $value,
            };
        }

        $this->record(
            'loan_amended',
            'Details changed: ' . implode(', ', array_keys($changes)),
            null,
            $at,
        );
    }

    /**
     * A loan with money against it is evidence, not clutter. Refuse its deletion;
     * the caller tombstones it only when this returns.
     */
    public function assertDeletable(): void
    {
        if ($this->paidSoFar > 0 || $this->penaltyPaid > 0) {
            throw new \DomainException('A loan with payments against it cannot be deleted.');
        }
    }

    // ---- reads -------------------------------------------------------------

    public function status(): LoanStatus
    {
        return $this->status;
    }

    public function nextDueDate(): ?string
    {
        return $this->nextDueDate;
    }

    public function numberOfPayments(): int
    {
        return $this->numberOfPayments;
    }

    public function paymentType(): PaymentType
    {
        return $this->paymentType;
    }

    /*
     * The four figures below are the LEDGER's, as they currently stand on the row.
     * They are returned as stored, with no reconciliation against the schedule.
     * Reconciling them is the payments/ledger module's job, not this one's.
     */

    public function paidSoFar(): int
    {
        return $this->paidSoFar;
    }

    public function loanBalance(): int
    {
        return $this->loanBalance;
    }

    public function paidInstallments(): int
    {
        return $this->paidInstallments;
    }

    public function penaltyPaid(): int
    {
        return $this->penaltyPaid;
    }

    // ---- internals ---------------------------------------------------------

    private function assertMove(LoanStatus $to): void
    {
        if (!$this->status->canMoveTo($to)) {
            throw new \DomainException(sprintf(
                'A %s loan cannot become %s.',
                $this->status->value,
                $to->value,
            ));
        }
    }

    private function record(string $type, string $description, ?int $amount, \DateTimeImmutable $at): void
    {
        $this->events[] = new TimelineEvent(
            type: $type,
            at: $at,
            description: $description,
            amount: $amount,
            balanceAfter: $this->loanBalance,
        );
    }

    /** @param list<InstallmentPlan> $schedule */
    private static function assertSchedule(array $schedule, LoanTerms $terms): void
    {
        if (count($schedule) !== $terms->numberOfPayments) {
            throw new \DomainException(sprintf(
                'The schedule has %d instalments; the terms say %d.',
                count($schedule),
                $terms->numberOfPayments,
            ));
        }

        $sum = 0;
        $previous = $terms->givenDate->format(self::DATE);

        foreach ($schedule as $index => $plan) {
            if (!$plan instanceof InstallmentPlan) {
                throw new \DomainException('A schedule holds only instalments.');
            }
            if ($plan->number !== $index + 1) {
                throw new \DomainException('Instalments must be numbered 1, 2, 3 … in order.');
            }

            $due = $plan->dueDate->format(self::DATE);
            if ($due <= $previous) {
                throw new \DomainException('Each instalment must fall due after the one before it, and after the loan is given.');
            }

            $previous = $due;
            $sum += $plan->amount;
        }

        // The arithmetic that must not leak: the plan has to account for every shilling.
        if ($sum !== $terms->totalToBePaid) {
            throw new \DomainException(sprintf(
                'The instalments total %d UGX but the loan total is %d UGX.',
                $sum,
                $terms->totalToBePaid,
            ));
        }
    }

    private static function requiredString(mixed $value, string $field): string
    {
        $text = is_string($value) ? trim($value) : '';

        if ($text === '') {
            throw new \DomainException(sprintf('%s cannot be empty.', $field));
        }

        return $text;
    }

    private static function optionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private static function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new \DomainException('Expected a whole number.');
    }

    private static function encode(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR);
    }

    private static function decode(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return $value;
        }

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
