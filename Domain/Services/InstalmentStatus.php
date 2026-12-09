<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

/**
 * What state an instalment is in, worked out from the money and the date.
 *
 * The `loan_installments.status` column is NOT read. It defaults to 'unpaid',
 * and the v1 app wrote 'pending' / 'paid' / 'overdue' and never wrote
 * 'partial', so the column cannot be trusted to say what is true. The payments
 * ledger moves `paid_amount`; the state follows from that and from the due date.
 *
 *   paid     paid_amount has reached amount
 *   overdue  not paid in full AND due_date is strictly before today
 *   partial  part paid, and not yet overdue
 *   unpaid   nothing paid, and not yet overdue
 *
 * The grace period is NOT here. It delays the late FEE (see RepaymentPosition),
 * never this status: an instalment one day past due is overdue.
 *
 * Dates are compared as `Y-m-d` strings, which order correctly, so the caller
 * must pass dates in that form (see dateOf()).
 */
final class InstalmentStatus
{
    public const string PAID    = 'paid';
    public const string PARTIAL = 'partial';
    public const string OVERDUE = 'overdue';
    public const string UNPAID  = 'unpaid';

    public static function of(int $amount, int $paid, string $dueDate, string $today): string
    {
        if ($paid >= $amount) {
            return self::PAID;
        }

        if ($dueDate < $today) {
            return self::OVERDUE;
        }

        return $paid > 0 ? self::PARTIAL : self::UNPAID;
    }

    /**
     * A DATE column as `Y-m-d`. Drivers hand a date back as `2026-12-13`, or
     * with a time part (`2026-12-13 00:00:00`, `…00:00:00.000` on SQL Server).
     * Only the date is meaningful here; a null stays null.
     */
    public static function dateOf(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }
}
