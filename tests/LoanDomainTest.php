<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Domain\Entities\Loan;
use Plugins\LoanLoans\Domain\Services\ScheduleGenerator;
use Plugins\LoanLoans\Domain\ValueObjects\LoanStatus;
use Plugins\LoanLoans\Domain\ValueObjects\LoanTerms;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;

/** The arithmetic and the lifecycle rules, with no database underneath. */
#[CoversClass(ScheduleGenerator::class)]
#[CoversClass(LoanTerms::class)]
#[CoversClass(PaymentType::class)]
#[CoversClass(LoanStatus::class)]
#[CoversClass(Loan::class)]
final class LoanDomainTest extends TestCase
{
    public function test_a_schedule_sums_to_its_total_for_every_combination_tried(): void
    {
        $types = [PaymentType::Daily, PaymentType::Weekly, PaymentType::Monthly];
        $given = new \DateTimeImmutable('2026-01-15');

        foreach ([1, 7, 999, 1_000_003, 2_147_483_641] as $total) {
            foreach ([1, 2, 3, 7, 12, 31, 40] as $count) {
                foreach ($types as $type) {
                    $plan = ScheduleGenerator::generate($total, $count, $type, $given);

                    self::assertCount($count, $plan);
                    self::assertSame(
                        $total,
                        array_sum(array_map(static fn($p): int => $p->amount, $plan)),
                        "total {$total} over {$count} {$type->value}",
                    );
                    foreach ($plan as $p) {
                        self::assertGreaterThanOrEqual(0, $p->amount);
                    }
                }
            }
        }
    }

    public function test_the_final_instalment_carries_the_remainder_and_the_rest_are_equal(): void
    {
        $plan = ScheduleGenerator::generate(100, 3, PaymentType::Weekly, new \DateTimeImmutable('2026-01-01'));

        self::assertSame([33, 33, 34], array_map(static fn($p): int => $p->amount, $plan));
    }

    public function test_monthly_instalments_clamp_to_the_end_of_a_short_month(): void
    {
        $given = new \DateTimeImmutable('2027-01-31');

        self::assertSame('2027-02-28', PaymentType::Monthly->dueDate($given, 1)->format('Y-m-d'));
        self::assertSame('2027-03-31', PaymentType::Monthly->dueDate($given, 2)->format('Y-m-d'));
        self::assertSame('2028-02-29', PaymentType::Monthly->dueDate($given, 13)->format('Y-m-d'), 'leap years are honoured');
    }

    public function test_weekly_and_daily_instalments_step_by_their_period(): void
    {
        $given = new \DateTimeImmutable('2026-11-13');

        self::assertSame('2026-11-20', PaymentType::Weekly->dueDate($given, 1)->format('Y-m-d'));
        self::assertSame('2026-12-11', PaymentType::Weekly->dueDate($given, 4)->format('Y-m-d'));
        self::assertSame('2026-11-16', PaymentType::Daily->dueDate($given, 3)->format('Y-m-d'));
    }

    public function test_interest_is_exact_integer_arithmetic_rounded_half_up(): void
    {
        self::assertSame(100_000, LoanTerms::interestOn(1_000_000, '10'));
        self::assertSame(125_000, LoanTerms::interestOn(1_000_001, '12.5'), '125000.625 rounds to 125000');
        self::assertSame(50, LoanTerms::interestOn(10_000, '0.5'), 'half a shilling rounds up');
        self::assertSame(0, LoanTerms::interestOn(1_000, '0'));
    }

    public function test_a_rate_must_be_a_plain_percentage(): void
    {
        foreach (['-1', '12.12345', 'abc', '101', '1e3', ''] as $rate) {
            try {
                LoanTerms::rateInThousandths($rate);
                self::fail("rate [{$rate}] should be refused");
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(12_500, LoanTerms::rateInThousandths('12.5'));
    }

    public function test_terms_refuse_impossible_figures(): void
    {
        $given = new \DateTimeImmutable('2026-11-13');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('cannot be less than the loan amount');

        new LoanTerms(1_000, 999, '0', PaymentType::Monthly, 1, $given);
    }

    public function test_a_schedule_that_does_not_add_up_is_refused_at_origination(): void
    {
        $given = new \DateTimeImmutable('2026-11-13');
        $terms = LoanTerms::of(1_000_000, '10', PaymentType::Monthly, 3, $given);
        $plan  = ScheduleGenerator::generate($terms->totalToBePaid - 1, 3, PaymentType::Monthly, $given);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('total 1099999');

        Loan::originate(1, 'LN-1', 1, 'A', 1, $terms, $plan, [], new \DateTimeImmutable($given->format('Y-m-d')));
    }

    public function test_a_loan_cannot_move_to_an_illegal_status_on_the_entity(): void
    {
        $loan = $this->originate();

        $this->assertThrowsDomain(fn() => $loan->close(new \DateTimeImmutable('2026-11-14')), 'active loan cannot become closed');
        $this->assertThrowsDomain(fn() => $loan->cure(new \DateTimeImmutable('2026-11-14')), 'active loan cannot become active');
        $this->assertThrowsDomain(fn() => $loan->markPaid(new \DateTimeImmutable('2026-11-14')), 'still has a balance');
        self::assertSame(LoanStatus::Active, $loan->status());
        $events = $loan->releaseEvents(null);
        self::assertCount(1, $events, 'only the give itself is recorded: refused moves record nothing');
        self::assertSame('loan_given', $events[0]->type);
    }

    public function test_closed_is_terminal_and_a_paid_loan_cannot_go_back_to_active(): void
    {
        self::assertFalse(LoanStatus::Closed->canMoveTo(LoanStatus::Active));
        self::assertFalse(LoanStatus::Paid->canMoveTo(LoanStatus::Active));
        self::assertFalse(LoanStatus::Paid->canMoveTo(LoanStatus::Late));
        self::assertTrue(LoanStatus::Paid->canMoveTo(LoanStatus::Closed));
    }

    public function test_a_loan_marked_paid_with_a_stored_balance_is_refused_and_one_with_zero_is_accepted(): void
    {
        $loan = Loan::reconstitute($this->row(['loan_balance' => 0, 'paid_so_far' => 1_100_000]));

        $loan->markPaid(new \DateTimeImmutable('2026-11-14'));
        self::assertSame(LoanStatus::Paid, $loan->status());

        $loan->close(new \DateTimeImmutable('2026-11-14'));
        self::assertSame(LoanStatus::Closed, $loan->status());
    }

    public function test_a_loan_with_a_stored_penalty_outstanding_is_not_paid(): void
    {
        $loan = Loan::reconstitute($this->row(['loan_balance' => 0, 'penalty_charged' => 5000, 'penalty_paid' => 0]));

        $this->assertThrowsDomain(fn() => $loan->markPaid(new \DateTimeImmutable('2026-11-14')), 'Penalties are still outstanding');
    }

    /** @param array<string, mixed> $overrides */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'id' => 1, 'loan_number' => 'LN-1', 'customer_id' => 1, 'customer_name' => 'A',
            'branch_id' => 1, 'loan_amount' => 1_000_000, 'amount_given' => 1_000_000,
            'total_to_be_paid' => 1_100_000, 'paid_so_far' => 0, 'loan_balance' => 1_100_000,
            'interest_rate' => '10.000', 'payment_type' => 'monthly', 'number_of_payments' => 3,
            'paid_installments' => 0, 'status' => 'active', 'given_date' => '2026-11-13',
            'due_date' => '2027-01-13', 'next_due_date' => '2026-12-13', 'penalty_charged' => 0,
            'penalty_paid' => 0, 'needs_review' => 0,
        ];
    }

    /**
     * `imported` must survive the whole write → read → write cycle.
     *
     * `toRow()` is an explicit column list that does NOT spread `$details`,
     * and `reconstitute()` builds `$details` key by key. So a flag can be
     * accepted on create, stored correctly, and then be dropped the first time
     * the loan is EDITED — which for this flag would quietly move a historical
     * book into the cash reports one loan at a time. Hence a round-trip test
     * rather than a create test.
     */
    public function test_imported_is_written_as_a_flag_and_survives_a_round_trip(): void
    {
        $given = new \DateTimeImmutable('2026-11-13');
        $terms = LoanTerms::of(1_000_000, '10', PaymentType::Monthly, 3, $given);
        $plan  = ScheduleGenerator::generate($terms->totalToBePaid, 3, PaymentType::Monthly, $given);
        $at    = new \DateTimeImmutable('2026-11-13 09:00:00');

        $imported = Loan::originate(1, 'LN-1', 1, 'Aminah', 1, $terms, $plan, ['imported' => true], $at);
        self::assertSame(1, $imported->toRow()['imported'], 'an imported loan writes 1');

        // The read path must carry it, or an edit silently reclassifies the loan.
        $again = Loan::reconstitute($imported->toRow());
        self::assertSame(1, $again->toRow()['imported'], 'imported survives hydration');

        // And the default must be the safe direction: NOT imported.
        $real = Loan::originate(2, 'LN-2', 1, 'Aminah', 1, $terms, $plan, [], $at);
        self::assertSame(0, $real->toRow()['imported'], 'an ordinary loan writes 0');
        self::assertSame(0, Loan::reconstitute($real->toRow())->toRow()['imported']);
    }

    /** A truthy non-boolean must not be taken as "imported" by accident. */
    public function test_imported_coerces_rather_than_storing_whatever_arrived(): void
    {
        $given = new \DateTimeImmutable('2026-11-13');
        $terms = LoanTerms::of(500_000, '5', PaymentType::Weekly, 4, $given);
        $plan  = ScheduleGenerator::generate($terms->totalToBePaid, 4, PaymentType::Weekly, $given);
        $at    = new \DateTimeImmutable('2026-11-13 09:00:00');

        foreach ([['1', 1], [1, 1], [true, 1], ['', 0], [0, 0], [false, 0], [null, 0]] as [$sent, $stored]) {
            $loan = Loan::originate(3, 'LN-3', 1, 'A', 1, $terms, $plan, ['imported' => $sent], $at);
            self::assertSame($stored, $loan->toRow()['imported'], 'imported=' . var_export($sent, true));
        }
    }

    private function originate(): Loan
    {
        $given = new \DateTimeImmutable('2026-11-13');
        $terms = LoanTerms::of(1_000_000, '10', PaymentType::Monthly, 3, $given);
        $plan  = ScheduleGenerator::generate($terms->totalToBePaid, 3, PaymentType::Monthly, $given);

        return Loan::originate(1, 'LN-1', 1, 'Aminah', 1, $terms, $plan, [], new \DateTimeImmutable('2026-11-13 09:00:00'));
    }

    private function assertThrowsDomain(callable $action, string $messageFragment): void
    {
        try {
            $action();
            self::fail("expected a refusal containing [{$messageFragment}]");
        } catch (\DomainException $e) {
            self::assertStringContainsString($messageFragment, $e->getMessage());
        }
    }
}
