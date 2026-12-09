<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

use Plugins\LoanLoans\Domain\ValueObjects\PenaltyCadence;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyTerms;

/**
 * How many late-fee units each overdue instalment owes as of a day, and how much
 * of that is NEW money. Pure: rows in, a plan out. The caller writes it.
 *
 * THE ALGORITHM, PER INSTALMENT
 *
 *   skip   if paid_amount >= amount              fees never reverse once paid
 *   skip   if due_date >= asOf                   the due date itself is not late
 *   lateDays = days(due_date, asOf) - graceDays  the grace delays the FEE only
 *   skip   if lateDays <= 0
 *   owed   = cadence daily ? lateDays : 1
 *   billed = max(penalty_units, penalty_applied ? 1 : 0)   legacy rows count as one
 *   skip   if owed <= billed                     idempotence: already billed
 *   add    = (owed - billed) * perUnit           the DELTA, never the whole again
 *   add    = min(add, remainingCap)              the cap is a total, across the loan
 *
 * Then `penalty_units` is set to `owed` even when the cap clipped the amount, so
 * the watermark stays honest and the same instalment is not revisited.
 *
 * THE GRACE PERIOD AND THE STATUS ARE DIFFERENT THINGS. This class decides fees.
 * The `late` status is LoanStatusRule's, and it has no grace in it.
 *
 * WHY THE DAY COUNT IS EXACT
 * Dates are UTC midnights, so the difference is a whole number of days with no
 * daylight-saving hour to lose or gain.
 */
final class PenaltyAccrual
{
    /**
     * @param  list<array<string, mixed>> $lines  loan_installments rows
     * @param  int                        $alreadyCharged  the loan's penalty_charged today
     * @return array{changes: list<array{id: int, units: int, add: int}>, added: int, untrustedDue: bool}
     */
    public static function plan(PenaltyTerms $terms, array $lines, int $alreadyCharged, string $asOf): array
    {
        $remaining = $terms->cap === null ? PHP_INT_MAX : max(0, $terms->cap - $alreadyCharged);

        $changes      = [];
        $added        = 0;
        $untrustedDue = false;

        $ordered = $lines;
        usort($ordered, static fn(array $a, array $b): int => (int) $a['installment_number'] <=> (int) $b['installment_number']);

        foreach ($ordered as $line) {
            $amount = (int) $line['amount'];
            $paid   = max(0, (int) $line['paid_amount']);

            if ($paid >= $amount) {
                continue;
            }

            $due = InstalmentStatus::dateOf($line['due_date'] ?? null) ?? '';
            if ($due === '' || $due >= $asOf) {
                continue;
            }

            $lateDays = self::days($due, $asOf) - $terms->graceDays;
            if ($lateDays <= 0) {
                continue;
            }

            $owed   = $terms->cadence === PenaltyCadence::Daily ? $lateDays : 1;
            $billed = max((int) ($line['penalty_units'] ?? 0), (int) ($line['penalty_applied'] ?? 0) > 0 ? 1 : 0);

            if ($owed <= $billed) {
                continue;
            }

            if (!$terms->trusted) {
                // Refused, not estimated. The caller flags the loan for a person.
                $untrustedDue = true;
                continue;
            }

            $add = min(($owed - $billed) * $terms->perUnit($amount), $remaining);
            $remaining -= $add;
            $added     += $add;

            $changes[] = ['id' => (int) $line['id'], 'units' => $owed, 'add' => $add];
        }

        return ['changes' => $changes, 'added' => $added, 'untrustedDue' => $untrustedDue];
    }

    /** Whole days from $from to $to, both `Y-m-d`, exact because both are UTC midnights. */
    public static function days(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) (new \DateTimeImmutable($from, $utc))->diff(new \DateTimeImmutable($to, $utc))->format('%r%a');
    }
}
