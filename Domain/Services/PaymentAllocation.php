<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

/**
 * Which instalments a payment lands on, and the inverse for a reversal.
 *
 * ALLOCATE is OLDEST-due first: the earliest unpaid shilling is settled before any
 * later one, and each instalment is filled up to its amount before the next is
 * touched.
 *
 * DEALLOCATE is NEWEST-due first. This is deliberately NOT the mirror image of
 * allocation, and the difference is the v1 behaviour being kept. A reversal takes
 * money back from the latest instalments first. Starting from a schedule that was
 * itself filled oldest-first, that is the exact inverse: apply a payment, then
 * reverse it, and every paid_amount returns to its prior value.
 *
 * Money left over after the schedule is exhausted is returned as `leftover`, not
 * dropped. The caller treats a non-zero leftover as a broken ledger.
 */
final class PaymentAllocation
{
    /**
     * @param  list<array<string, mixed>> $lines  loan_installments rows
     * @return array{paid: array<int, int>, leftover: int}  new paid_amount by installment id
     */
    public static function allocate(int $amount, array $lines): array
    {
        $ordered = self::byDue($lines, ascending: true);
        $paid    = [];
        $left    = $amount;

        foreach ($ordered as $line) {
            $id       = (int) $line['id'];
            $instAmt  = (int) $line['amount'];
            $current  = max(0, (int) $line['paid_amount']);
            $owed     = max(0, $instAmt - $current);
            $take     = min($left, $owed);

            $paid[$id] = $current + $take;
            $left     -= $take;
        }

        return ['paid' => $paid, 'leftover' => $left];
    }

    /**
     * @param  list<array<string, mixed>> $lines  loan_installments rows
     * @return array{paid: array<int, int>, leftover: int}
     */
    public static function deallocate(int $amount, array $lines): array
    {
        $ordered = self::byDue($lines, ascending: false);
        $paid    = [];
        $left    = $amount;

        foreach ($ordered as $line) {
            $id      = (int) $line['id'];
            $current = max(0, (int) $line['paid_amount']);
            $take    = min($left, $current);

            $paid[$id] = $current - $take;
            $left     -= $take;
        }

        return ['paid' => $paid, 'leftover' => $left];
    }

    /**
     * @param  list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function byDue(array $lines, bool $ascending): array
    {
        usort($lines, static function (array $a, array $b) use ($ascending): int {
            $cmp = strcmp(InstalmentStatus::dateOf($a['due_date'] ?? null) ?? '', InstalmentStatus::dateOf($b['due_date'] ?? null) ?? '')
                ?: ((int) $a['installment_number'] <=> (int) $b['installment_number']);

            return $ascending ? $cmp : -$cmp;
        });

        return $lines;
    }
}
