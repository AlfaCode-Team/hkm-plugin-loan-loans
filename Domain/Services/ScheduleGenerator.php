<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

use Plugins\LoanLoans\Domain\ValueObjects\InstallmentPlan;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;

/**
 * Builds the PLAN for a loan: how much falls due on which day.
 *
 * This is the schedule, not the ledger. It is fixed when the loan is written and
 * never recomputed from payments. What has actually been paid is the payment
 * ledger's answer, which this class does not see.
 *
 * ROUNDING: each instalment is total ÷ count, rounded down to the shilling, and
 * the final instalment carries the remainder. The amounts therefore sum to
 * total_to_be_paid EXACTLY. A float split would leak shillings: 100 over 3 is
 * 33.33 three times, which is 99.99 and a phantom shilling somewhere.
 */
final class ScheduleGenerator
{
    /** @return list<InstallmentPlan> */
    public static function generate(
        int $totalToBePaid,
        int $count,
        PaymentType $type,
        \DateTimeImmutable $givenDate,
    ): array {
        if ($count < 1) {
            throw new \DomainException('A schedule needs at least one instalment.');
        }
        if ($totalToBePaid < 0) {
            throw new \DomainException('A schedule cannot total less than zero.');
        }

        $base      = intdiv($totalToBePaid, $count);
        $remainder = $totalToBePaid - $base * $count; // 0 <= remainder < count

        $plan = [];
        for ($n = 1; $n <= $count; $n++) {
            $amount = $n === $count ? $base + $remainder : $base;
            $plan[] = new InstallmentPlan($n, $type->dueDate($givenDate, $n), $amount);
        }

        return $plan;
    }
}
