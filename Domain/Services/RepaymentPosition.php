<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\Services;

use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyTerms;

/**
 * Where one loan stands on one day: what is due, what is overdue, the late fee
 * still owed, and the figure to prefill on the payment screen.
 *
 * Pure. It takes the loan row and its instalment rows and a `today`; it reads
 * no database and no clock, so every rule here is testable by construction.
 *
 * THE RULES THAT MUST HOLD
 *
 *  - An instalment is DUE when it is unpaid and its due date is today or
 *    earlier. It is OVERDUE only when strictly earlier than today.
 *  - `suggestedPayment` = the unpaid portion of every due instalment + the
 *    unpaid late fee. It is the SAME figure the reports plugin's collection
 *    list totals per loan (its AMOUNT_DUE), so the list and the payment
 *    prefill cannot disagree. A loan the collection list would not show
 *    (not active or late, or with no balance) has a suggested payment of 0.
 *  - The late fee owed is `penalty_charged - penalty_paid`, floored at zero:
 *    an overpaid fee cannot reduce what is owed on the instalments.
 *  - When nothing is due, the next instalment is OFFERED through
 *    `upcomingAmount` / `upcomingDueDate`. It is not part of `suggestedPayment`.
 *
 * Money is whole UGX throughout. Nothing here is a float.
 */
final class RepaymentPosition
{
    /**
     * @param  array<string, mixed>       $loan   a `loans` row
     * @param  list<array<string, mixed>> $lines  `loan_installments` rows (any order)
     * @return array<string, mixed>               the LoanPosition shape, camelCase
     */
    public static function of(array $loan, array $lines, string $today): array
    {
        $status      = (string) ($loan['status'] ?? 'active');
        $cleared     = (int) ($loan['loan_balance'] ?? 0) <= 0;
        $collectible = !$cleared && in_array($status, ['active', 'late'], true);

        $rows = self::rows($lines, $today);

        $unpaid   = array_values(array_filter($rows, static fn(array $r): bool => $r['left'] > 0));
        $due      = $collectible ? array_values(array_filter($unpaid, static fn(array $r): bool => $r['dueDate'] <= $today)) : [];
        $arrears  = array_values(array_filter($unpaid, static fn(array $r): bool => $r['dueDate'] < $today));
        $paid     = array_values(array_filter($rows, static fn(array $r): bool => $r['left'] === 0));
        $ahead    = array_values(array_filter($paid, static fn(array $r): bool => $r['dueDate'] > $today));
        $nextUnpaid = $unpaid[0] ?? null;
        $final      = $rows === [] ? null : $rows[array_key_last($rows)];

        $dueNowAmount = self::sum($due, 'left');
        $charged      = (int) ($loan['penalty_charged'] ?? 0);
        $feePaid      = (int) ($loan['penalty_paid'] ?? 0);
        $feeOwed      = max(0, $charged - $feePaid);
        $arrearsAmount = self::sum($arrears, 'left');

        $offerNext = $collectible && $due === [] && $nextUnpaid !== null;

        // The fee terms, read the same way the accrual reads them, so the position and
        // the charge cannot disagree about cadence or grace.
        $terms = PenaltyTerms::fromRow($loan);

        return [
            'status'               => $status,
            'unit'                 => self::unit((string) ($loan['payment_type'] ?? 'weekly')),
            'standardInstalment'   => $nextUnpaid !== null
                ? $nextUnpaid['amount']
                : (int) ($loan['next_installment_amount'] ?? 0),
            'finalInstalment'      => $final !== null ? $final['left'] : 0,
            'finalDueDate'         => $final['dueDate'] ?? null,
            'paidInstallments'     => count($paid),
            'numberOfPayments'     => (int) ($loan['number_of_payments'] ?? count($rows)),
            'weeksAhead'           => count($ahead),
            'arrearsCount'         => count($arrears),
            'arrearsAmount'        => $arrearsAmount,
            'penaltyPerPeriod'     => (int) ($loan['late_payment_penalty'] ?? 0),
            'penaltyCharged'       => $charged,
            'penaltyPaid'          => $feePaid,
            'penaltyOutstanding'   => $feeOwed,
            'penaltyBasis'         => $terms->cadence->value,
            'penaltyGraceDays'     => $terms->graceDays,
            'penaltyType'          => $terms->type?->value,
            'penaltyCap'           => $terms->cap,
            'penaltyTermsTrusted'  => $terms->trusted,
            'penaltyUntrustedBecause' => $terms->untrustedBecause,
            'dueNowAmount'         => $dueNowAmount,
            'dueInstalments'       => array_map(
                static fn(array $r): array => [
                    'installmentNumber' => $r['number'],
                    'dueDate'           => $r['dueDate'],
                    'amount'            => $r['left'],
                    'overdue'           => $r['dueDate'] < $today,
                ],
                $due,
            ),
            'suggestedPayment'     => $collectible ? $dueNowAmount + $feeOwed : 0,
            'upcomingAmount'       => $offerNext ? $nextUnpaid['left'] : 0,
            'upcomingDueDate'      => $offerNext ? $nextUnpaid['dueDate'] : null,
            'nextDueDate'          => $nextUnpaid['dueDate'] ?? null,
            'nextDueAmount'        => $nextUnpaid['left'] ?? 0,
            'coveredUntil'         => $paid === [] ? null : self::latestDue($paid),
            'isAhead'              => !$cleared && count($ahead) > 0 && $arrears === [],
            'isBehind'             => !$cleared && $arrears !== [],
            'isCleared'            => $cleared,
            // Interest-on-balance is not modelled in v2 yet. These are null, as
            // they are for every non-interest loan in v1, so a consumer reading
            // them gets "not applicable" rather than a wrong zero.
            'interestOutstanding'  => null,
            'principalOutstanding' => null,
            'payoffAmount'         => null,
            'principalLeft'        => null,
            'remainingPlan'        => null,
        ];
    }

    /**
     * Normalise each instalment to what the position needs, in number order.
     *
     * @param  list<array<string, mixed>> $lines
     * @return list<array{number: int, dueDate: string, amount: int, left: int}>
     */
    private static function rows(array $lines, string $today): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $amount = (int) ($line['amount'] ?? 0);
            $paid   = max(0, (int) ($line['paid_amount'] ?? 0));

            $rows[] = [
                'number'  => (int) $line['installment_number'],
                'dueDate' => InstalmentStatus::dateOf($line['due_date'] ?? null) ?? '',
                'amount'  => $amount,
                'left'    => max(0, $amount - $paid),
            ];
        }

        usort($rows, static fn(array $a, array $b): int => $a['number'] <=> $b['number']);

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function sum(array $rows, string $field): int
    {
        return array_sum(array_map(static fn(array $r): int => (int) $r[$field], $rows));
    }

    /** @param list<array<string, mixed>> $rows */
    private static function latestDue(array $rows): string
    {
        return max(array_column($rows, 'dueDate'));
    }

    private static function unit(string $paymentType): string
    {
        return match (PaymentType::tryFrom($paymentType)) {
            PaymentType::Monthly => 'month',
            PaymentType::Daily   => 'day',
            default              => 'week',
        };
    }
}
