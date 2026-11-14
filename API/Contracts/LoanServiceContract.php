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
 * penalty_paid, penalty_charged) are the payment ledger's, as currently stored.
 * This domain does not derive or reconcile them.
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
     * Give a loan: writes the loan, its full instalment schedule and its first
     * timeline event, in one transaction, under one revision.
     *
     * @param  array<string, mixed> $input
     * @return array{loan: array<string, mixed>, schedule: list<array<string, mixed>>, timeline: list<array<string, mixed>>}
     */
    public function create(array $input): array;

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
     * The `loans.status` value that means "in arrears".
     *
     * Published because another module needs to ask the question "who is
     * behind on payments?" and the answer is this module's to define. A
     * consumer that hardcodes the literal instead goes silently wrong the day
     * this module decides arrears means something else — a report that simply
     * returns nobody, with no error to notice.
     */
    public function arrearsStatus(): string;
}