<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

use Plugins\LoanLoans\Domain\ValueObjects\InstallmentPlan;
use Plugins\LoanLoans\Domain\ValueObjects\LoanTerms;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;

/**
 * The one place a loan's terms and its instalment plan are computed.
 *
 * Loan creation and the customer quote both call this. A quote that computed
 * the plan any other way would show a number the loan then does not honour, so
 * there is deliberately no second implementation of either step.
 */
final class LoanPlanner
{
    /** @return array{terms: LoanTerms, schedule: list<InstallmentPlan>} */
    public static function plan(
        int $loanAmount,
        string $interestRate,
        PaymentType $paymentType,
        int $numberOfPayments,
        \DateTimeImmutable $givenDate,
        int $officeCharge = 0,
        ?int $totalToBePaid = null,
    ): array {
        $terms = LoanTerms::of(
            loanAmount: $loanAmount,
            interestRate: $interestRate,
            paymentType: $paymentType,
            numberOfPayments: $numberOfPayments,
            givenDate: $givenDate,
            officeCharge: $officeCharge,
            totalToBePaid: $totalToBePaid,
        );

        $schedule = ScheduleGenerator::generate(
            $terms->totalToBePaid,
            $terms->numberOfPayments,
            $terms->paymentType,
            $terms->givenDate,
        );

        return ['terms' => $terms, 'schedule' => $schedule];
    }
}
