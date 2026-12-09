<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Domain\Services\InstalmentStatus;
use Plugins\LoanLoans\Domain\Services\RepaymentPosition;

/**
 * The position rules, with no database: the same loan and schedule, a `today`
 * chosen per case, and the figures the screens and the collection list read.
 */
#[CoversClass(RepaymentPosition::class)]
#[CoversClass(InstalmentStatus::class)]
final class RepaymentPositionTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function loan(array $overrides = []): array
    {
        return $overrides + [
            'status'                 => 'late',
            'loan_balance'           => 1_100_000,
            'payment_type'           => 'monthly',
            'number_of_payments'     => 3,
            'late_payment_penalty'   => 5_000,
            'late_penalty_config'    => '{"apply":"daily","gracePeriod":2}',
            'penalty_charged'        => 0,
            'penalty_paid'           => 0,
            'next_installment_amount' => 366_666,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function lines(int $paid1 = 0, int $paid2 = 0, int $paid3 = 0): array
    {
        return [
            ['installment_number' => 1, 'due_date' => '2026-12-13', 'amount' => 366_666, 'paid_amount' => $paid1],
            ['installment_number' => 2, 'due_date' => '2027-01-13', 'amount' => 366_666, 'paid_amount' => $paid2],
            ['installment_number' => 3, 'due_date' => '2027-02-13', 'amount' => 366_668, 'paid_amount' => $paid3],
        ];
    }

    public static function statusCases(): array
    {
        return [
            'paid in full, past due is still paid'        => [1000, 1000, '2026-01-01', '2026-12-20', InstalmentStatus::PAID],
            'overpaid counts as paid'                     => [1000, 1200, '2026-12-01', '2026-12-20', InstalmentStatus::PAID],
            'unpaid, due yesterday is overdue'            => [1000, 0, '2026-12-19', '2026-12-20', InstalmentStatus::OVERDUE],
            'due today is NOT overdue (strict)'           => [1000, 0, '2026-12-20', '2026-12-20', InstalmentStatus::UNPAID],
            'due tomorrow, nothing paid is unpaid'        => [1000, 0, '2026-12-21', '2026-12-20', InstalmentStatus::UNPAID],
            'part paid, not yet due is partial'           => [1000, 400, '2026-12-21', '2026-12-20', InstalmentStatus::PARTIAL],
            'part paid and past due is overdue'           => [1000, 400, '2026-12-19', '2026-12-20', InstalmentStatus::OVERDUE],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusCases')]
    public function test_an_instalments_state_comes_from_its_money_and_its_date(
        int $amount, int $paid, string $due, string $today, string $expected,
    ): void {
        self::assertSame($expected, InstalmentStatus::of($amount, $paid, $due, $today));
    }

    public function test_a_date_column_is_reduced_to_its_day(): void
    {
        self::assertSame('2026-12-13', InstalmentStatus::dateOf('2026-12-13 00:00:00.000'));
        self::assertSame('2026-12-13', InstalmentStatus::dateOf('2026-12-13'));
        self::assertNull(InstalmentStatus::dateOf(null));
    }

    public function test_an_overdue_loan_suggests_the_overdue_instalment_plus_the_unpaid_fee(): void
    {
        $p = RepaymentPosition::of(
            self::loan(['penalty_charged' => 5_000, 'penalty_paid' => 1_000]),
            self::lines(),
            '2026-12-20',
        );

        self::assertSame(366_666, $p['dueNowAmount']);
        self::assertSame(4_000, $p['penaltyOutstanding'], 'fee owed = charged − paid');
        self::assertSame(370_666, $p['suggestedPayment']);
        self::assertSame(1, $p['arrearsCount']);
        self::assertSame(366_666, $p['arrearsAmount']);
        self::assertTrue($p['isBehind']);
        self::assertFalse($p['isAhead']);
        self::assertSame(
            [['installmentNumber' => 1, 'dueDate' => '2026-12-13', 'amount' => 366_666, 'overdue' => true]],
            $p['dueInstalments'],
        );
        self::assertSame('2026-12-13', $p['nextDueDate']);
        self::assertSame(366_666, $p['nextDueAmount']);
        self::assertSame(0, $p['upcomingAmount'], 'something is due, so nothing is merely offered');
    }

    public function test_an_instalment_due_today_is_owed_today_but_not_overdue(): void
    {
        $p = RepaymentPosition::of(self::loan(['status' => 'active']), self::lines(), '2026-12-13');

        self::assertSame(366_666, $p['dueNowAmount']);
        self::assertFalse($p['dueInstalments'][0]['overdue']);
        self::assertSame(0, $p['arrearsCount']);
        self::assertFalse($p['isBehind']);
    }

    public function test_nothing_due_yet_suggests_nothing_and_offers_the_next_instalment(): void
    {
        $p = RepaymentPosition::of(self::loan(['status' => 'active']), self::lines(), '2026-11-20');

        self::assertSame(0, $p['dueNowAmount']);
        self::assertSame([], $p['dueInstalments']);
        self::assertSame(0, $p['suggestedPayment'], 'an early payment is an offer, never money due');
        self::assertSame(366_666, $p['upcomingAmount']);
        self::assertSame('2026-12-13', $p['upcomingDueDate']);
    }

    public function test_a_part_paid_instalment_is_owed_only_what_is_left_on_it(): void
    {
        $p = RepaymentPosition::of(self::loan(), self::lines(paid1: 100_000), '2026-12-20');

        self::assertSame(266_666, $p['dueNowAmount']);
        self::assertSame(266_666, $p['dueInstalments'][0]['amount']);
        self::assertSame(266_666, $p['arrearsAmount']);
    }

    public function test_an_overpaid_fee_cannot_reduce_what_the_instalments_owe(): void
    {
        $p = RepaymentPosition::of(
            self::loan(['penalty_charged' => 1_000, 'penalty_paid' => 3_000]),
            self::lines(),
            '2026-12-20',
        );

        self::assertSame(0, $p['penaltyOutstanding']);
        self::assertSame(366_666, $p['suggestedPayment']);
    }

    public function test_a_loan_the_collection_list_would_not_show_suggests_nothing(): void
    {
        // The reports collection list only lists active or late loans with a balance.
        $closed = RepaymentPosition::of(self::loan(['status' => 'closed']), self::lines(), '2026-12-20');
        self::assertSame(0, $closed['suggestedPayment']);
        self::assertSame([], $closed['dueInstalments']);

        $cleared = RepaymentPosition::of(
            self::loan(['status' => 'paid', 'loan_balance' => 0]),
            self::lines(366_666, 366_666, 366_668),
            '2026-12-20',
        );
        self::assertTrue($cleared['isCleared']);
        self::assertSame(0, $cleared['suggestedPayment']);
        self::assertFalse($cleared['isBehind']);
    }

    public function test_the_final_instalment_is_the_highest_number_whatever_order_the_rows_arrive_in(): void
    {
        $shuffled = array_reverse(self::lines());
        $p        = RepaymentPosition::of(self::loan(['status' => 'active']), $shuffled, '2026-11-20');

        self::assertSame(366_668, $p['finalInstalment']);
        self::assertSame('2027-02-13', $p['finalDueDate']);
        self::assertSame(366_666, $p['standardInstalment'], 'the first unpaid line, by number');
    }

    public function test_paid_instalments_drive_the_covered_until_date_and_the_ahead_flag(): void
    {
        $p = RepaymentPosition::of(
            self::loan(['status' => 'active']),
            self::lines(366_666, 0, 0),
            '2026-11-20',
        );

        self::assertSame(1, $p['paidInstallments']);
        self::assertSame(1, $p['weeksAhead'], 'paid, and falls after today');
        self::assertSame('2026-12-13', $p['coveredUntil']);
        self::assertTrue($p['isAhead']);
        self::assertFalse($p['isBehind']);
    }

    public function test_the_payment_unit_and_the_fee_terms_come_from_the_loan(): void
    {
        $weekly = RepaymentPosition::of(self::loan(['payment_type' => 'weekly']), self::lines(), '2026-12-20');
        self::assertSame('week', $weekly['unit']);

        $daily = RepaymentPosition::of(self::loan(['payment_type' => 'daily']), self::lines(), '2026-12-20');
        self::assertSame('day', $daily['unit']);

        $terms = RepaymentPosition::of(
            self::loan(['late_penalty_config' => ['apply' => 'once', 'gracePeriod' => 3]]),
            self::lines(),
            '2026-12-20',
        );
        self::assertSame('once', $terms['penaltyBasis']);
        self::assertSame(3, $terms['penaltyGraceDays']);

        $none = RepaymentPosition::of(self::loan(['late_penalty_config' => null]), self::lines(), '2026-12-20');
        self::assertSame('once', $none['penaltyBasis'], 'no terms recorded means the once-only rule');
        self::assertSame(0, $none['penaltyGraceDays']);
    }

    public function test_interest_on_balance_fields_are_null_because_v2_does_not_model_them_yet(): void
    {
        $p = RepaymentPosition::of(self::loan(), self::lines(), '2026-12-20');

        foreach (['interestOutstanding', 'principalOutstanding', 'payoffAmount', 'principalLeft', 'remainingPlan'] as $key) {
            self::assertNull($p[$key], $key);
        }
    }

    /**
     * The collection list and the payment prefill must never disagree. Across a
     * spread of days and part-payments, the suggestion is always the due
     * instalments plus the fee, and the list lines add back to it.
     */
    public function test_the_suggestion_is_always_the_due_lines_plus_the_fee(): void
    {
        foreach (['2026-11-01', '2026-12-13', '2026-12-14', '2027-01-20', '2027-03-01'] as $today) {
            foreach ([0, 150_000, 366_666] as $paid1) {
                $p = RepaymentPosition::of(
                    self::loan(['penalty_charged' => 7_000, 'penalty_paid' => 2_500]),
                    self::lines($paid1, 0, 0),
                    $today,
                );

                $listed = array_sum(array_column($p['dueInstalments'], 'amount'));
                self::assertSame($listed + $p['penaltyOutstanding'], $p['suggestedPayment'], $today);
                self::assertSame($listed, $p['dueNowAmount'], $today);
            }
        }
    }
}
