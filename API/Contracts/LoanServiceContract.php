<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\API\Contracts;

/**
 * The published surface of the loans domain.
 *
 * Every write here takes a sync revision inside its transaction, so a loan
 * changed on the web reaches the field officers' handsets on their next pull.
 *
 * The balance figures returned (paid_so_far, loan_balance, paid_installments,
 * penalty_paid, penalty_charged) are DERIVED HERE, by the payments ledger
 * (accruePenalties, applyPayment, reversePayment). The server is their authority:
 * a device does not compute them and sync the result up.
 */
interface LoanServiceContract
{
    /**
     * @param  array<string, mixed> $filters  status (comma list), branch_id,
     *         field_officer_id, customer_id, overdue, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, per_page: int, total: int}
     */
    public function list(array $filters): array;

    /**
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    public function show(int $id): array;

    /**
     * The repayment schedule: every instalment with its due date, amount, paid
     * amount and derived status (paid | partial | overdue | unpaid). The stored
     * status column is not read; see InstalmentStatus.
     *
     * @return list<array<string, mixed>>
     */
    public function installments(int $loanId): array;

    /**
     * The loan's event ledger, newest first — disbursement, payments, corrections,
     * status changes.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(int $loanId): array;

    /**
     * Where this loan stands RIGHT NOW: what is due, what is overdue, the unpaid
     * late fee, and the suggested payment. Derived from the schedule and the
     * stored penalty figures; nothing is written.
     *
     * `suggestedPayment` equals the collection list's per-loan total: the unpaid
     * portion of every instalment due today or earlier, plus the unpaid late fee.
     * `upcomingAmount` offers the next instalment when nothing is due yet, and is
     * not part of `suggestedPayment`.
     *
     * @return array<string, mixed>
     */
    public function position(int $loanId): array;

    /**
     * May this customer take a loan, and for how much? This module answers the
     * loan side only: whether the customer is still running an open loan. The
     * cash drawer is not visible here, so the payload says `cashChecked: false`.
     *
     * @param  array<string, mixed> $input  customer_id (required), amount (optional, whole UGX)
     * @return array{customerId: int, amount: ?int, canBorrow: bool, openLoan: ?array<string, mixed>, reason: ?string, cashChecked: bool}
     */
    public function eligibility(array $input): array;

    /**
     * Give a loan: writes the loan, its full instalment schedule and its first
     * timeline event, in one transaction, under one revision.
     *
     * @param  array<string, mixed> $input
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    public function create(array $input): array;

    /**
     * What a loan WOULD cost, before it is given: the total repayable, the
     * interest, the amount handed over net of the office charge, and every
     * instalment. Runs the same planner as create(), so the figures match what
     * create() then writes. Writes nothing: no row, no revision, no id.
     *
     * @param  array<string, mixed> $input  loan_amount, interest_rate, payment_type,
     *         number_of_payments, given_date (required); office_charge, total_to_be_paid (optional)
     * @return array<string, mixed>
     */
    public function quote(array $input): array;

    /**
     * Change the details that may move after a loan is given. Terms and the
     * schedule are refused.
     *
     * @param  array<string, mixed> $changes
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    public function update(int $id, array $changes): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function markLate(int $id): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function cure(int $id): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function markPaid(int $id): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function close(int $id): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function flagForReview(int $id, string $reason): array;

    /** @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>} */
    public function clearReview(int $id, string $note): array;

    /** Tombstone a loan, and its schedule and timeline with it. Refused once money has been paid against it. */
    public function delete(int $id): void;

    /**
     * Accrue the late fees that have fallen due, up to `$asOf` (default today),
     * and return the loan's new position. Idempotent: running it twice on the same
     * day charges once. The grace period delays the fee, never the `late` status.
     *
     * @return array<string, mixed>  the position, plus `accrued` (whole UGX added by this call)
     */
    public function accruePenalties(int $loanId, ?string $asOf = null): array;

    /**
     * Apply money received against a loan: the late fee first, then the loan
     * itself, oldest instalment first. Refuses an amount above what is owed.
     *
     * `$payment` carries `amount` (whole UGX, above zero), `paidOn` (Y-m-d, not
     * before the loan was given and not after today) and `id` (for the timeline).
     * Floats are refused, never truncated.
     *
     * @param  array<string, mixed> $payment
     * @return array<string, mixed>  the position, plus `applied` => {amount, penaltyPart, loanPart}.
     *         The caller stores penaltyPart and loanPart on its payment row: reversePayment needs them.
     */
    public function applyPayment(int $loanId, array $payment): array;

    /**
     * Take back a payment previously applied, for a void or a correction. The
     * inverse of applyPayment: money comes back newest instalment first. A fee that
     * was paid becomes owed again. Nothing here reduces penalty_charged.
     *
     * `$payment` carries `amount`, `loanPart` and `penaltyPart` exactly as applyPayment
     * returned them, and `id`.
     *
     * @param  array<string, mixed> $payment
     * @return array<string, mixed>  the position, plus `reversed` => {amount, penaltyPart, loanPart}
     */
    public function reversePayment(int $loanId, array $payment): array;

    /**
     * The `loans.status` value that means "in arrears".
     *
     * The status is DERIVED from the schedule by the payments ledger (LoanStatusRule)
     * whenever it writes: a loan is `late` because an instalment is past due, not
     * because somebody pressed a button. The stored value is as fresh as the last
     * ledger write, so a consumer filtering on it sees a loan go late once a fee run
     * or a payment has recorded it.
     *
     * Published because another module needs to ask the question "who is
     * behind on payments?" and the answer is this module's to define. A
     * consumer that hardcodes the literal instead goes silently wrong the day
     * this module decides arrears means something else — a report that simply
     * returns nobody, with no error to notice.
     */
    public function arrearsStatus(): string;
}