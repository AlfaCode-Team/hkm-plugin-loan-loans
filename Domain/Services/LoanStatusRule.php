<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

/**
 * The loan's status, derived from its schedule and the day. It replaces the
 * manual `markLate` button as the thing that decides who is in arrears.
 *
 *   closed   stays closed. The file is archived, and nothing re-opens it here
 *   paid     the stored balance has reached zero
 *   late     some unpaid instalment is strictly past its due date
 *   active   otherwise
 *
 * An instalment is overdue by InstalmentStatus, which has no grace in it. The
 * grace period delays the late FEE (PenaltyAccrual), never this status.
 *
 * `daysOverdue` is measured from the EARLIEST overdue instalment, as v1 did.
 */
final class LoanStatusRule
{
    /**
     * @param  list<array<string, mixed>> $lines  loan_installments rows
     * @return array{status: string, days_overdue: ?int, next_due_date: ?string, paid_installments: int}
     */
    public static function of(string $current, int $balance, array $lines, string $asOf): array
    {
        $earliestOverdue = null;
        $earliestUnpaid  = null;
        $paidCount       = 0;

        foreach ($lines as $line) {
            $amount = (int) $line['amount'];
            $paid   = max(0, (int) $line['paid_amount']);
            $due    = InstalmentStatus::dateOf($line['due_date'] ?? null) ?? '';

            if ($paid >= $amount) {
                $paidCount++;
                continue;
            }

            if ($earliestUnpaid === null || $due < $earliestUnpaid) {
                $earliestUnpaid = $due;
            }

            if (InstalmentStatus::of($amount, $paid, $due, $asOf) === InstalmentStatus::OVERDUE
                && ($earliestOverdue === null || $due < $earliestOverdue)) {
                $earliestOverdue = $due;
            }
        }

        if ($current === 'closed') {
            $status = 'closed';
        } elseif ($balance <= 0) {
            $status = 'paid';
        } elseif ($earliestOverdue !== null) {
            $status = 'late';
        } else {
            $status = 'active';
        }

        $daysOverdue = $status === 'late' && $earliestOverdue !== null
            ? PenaltyAccrual::days($earliestOverdue, $asOf)
            : null;

        return [
            'status'            => $status,
            'days_overdue'      => $daysOverdue,
            'next_due_date'     => $balance > 0 ? $earliestUnpaid : null,
            'paid_installments' => $paidCount,
        ];
    }
}
