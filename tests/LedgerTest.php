<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanLedger;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

/**
 * The payments ledger, through the real service on the real driver.
 *
 * Each test pins one defect the v1 app shipped with, or one rule the brief fixes:
 * the 250x penalty overcharge, the cap that disappeared on a parsed string, fees
 * charged twice on one day, a grace period that delayed the status, allocation that
 * ran the wrong way for a reversal, an overpayment that was accepted, and a float
 * that crept into a figure.
 */
#[CoversClass(LoanService::class)]
#[CoversClass(LoanLedger::class)]
final class LedgerTest extends TestCase
{
    private ?LoanHarness $h = null;

    protected function tearDown(): void
    {
        // Positively identified: the one database this test created.
        $this->h?->destroy();
        $this->h = null;
    }

    private function h(): LoanHarness
    {
        return $this->h ??= new LoanHarness();
    }

    /** The standard loan: 1,000,000 at 10% → 1,100,000 over 3 monthly instalments, first due 13 Dec. */
    private function standard(LoanHarness $h, array $overrides = []): int
    {
        return (int) $h->loans->create(LoanHarness::loanInput($overrides + ['office_charge' => 0]))['loan']['id'];
    }

    /** 500,000 at 20% → 600,000 over 6 instalments of 100,000, first due 13 Dec. */
    private function fiveHundredThousand(LoanHarness $h, array $overrides = []): int
    {
        return $this->standard($h, $overrides + [
            'loan_amount'        => 500_000,
            'interest_rate'      => '20',
            'total_to_be_paid'   => 600_000,
            'number_of_payments' => 6,
        ]);
    }

    private function row(LoanHarness $h, int $id): array
    {
        return $h->db->queryOne('SELECT * FROM loans WHERE id = :id', ['id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    private function lines(LoanHarness $h, int $id): array
    {
        return $h->db->query(
            'SELECT * FROM loan_installments WHERE loan_id = :id ORDER BY installment_number',
            ['id' => $id],
        );
    }

    /**
     * Every column the ledger is allowed to move, as strings, so SQLite and MySQL agree.
     * `rev`, `updated_at` and `device_id` are excluded: a write always moves them, by design.
     *
     * @return array<string, mixed>
     */
    private function snapshot(LoanHarness $h, int $id): array
    {
        $loan = $this->row($h, $id);
        $keep = ['paid_so_far', 'loan_balance', 'paid_installments', 'penalty_charged', 'penalty_paid',
            'next_due_date', 'status', 'days_overdue', 'needs_review'];

        $out = ['loan' => array_map(static fn($v) => $v === null ? null : (string) $v, array_intersect_key($loan, array_flip($keep)))];
        foreach ($this->lines($h, $id) as $line) {
            $out['line' . $line['installment_number']] = array_map(
                static fn($v) => $v === null ? null : (string) $v,
                array_intersect_key($line, array_flip(['paid_amount', 'status', 'paid_date', 'penalty_units', 'penalty_applied'])),
            );
        }

        return $out;
    }

    /** @param array<mixed> $value */
    private static function assertNoFloat(mixed $value, string $at = 'result'): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                self::assertNoFloat($inner, $at . '.' . $key);
            }

            return;
        }

        self::assertFalse(is_float($value), $at . ' is a float: ' . var_export($value, true));
    }

    // ---- the 250x overcharge ------------------------------------------------

    public function test_a_five_percent_fee_on_a_100000_instalment_accrues_5000_not_25000000(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 5]);

        $h->clock->set('2026-12-20 09:00:00');
        $out = $h->loans->accruePenalties($id, '2026-12-20');

        self::assertSame(5_000, $out['accrued'], 'one unit at 5% of 100,000');
        self::assertSame(5_000, (int) $this->row($h, $id)['penalty_charged']);
        self::assertSame(5_000, $out['penaltyCharged']);
        self::assertNotSame(25_000_000, (int) $this->row($h, $id)['penalty_charged']);
    }

    public function test_the_stored_rate_is_read_as_a_rate_so_pre_multiplying_it_is_impossible(): void
    {
        $h = $this->h();
        // The v1 wizard stored 25,000 here, which is the AMOUNT. The v2 meaning of 25 is a 25% rate.
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 25]);

        $h->clock->set('2026-12-20 09:00:00');
        self::assertSame(25_000, $h->loans->accruePenalties($id, '2026-12-20')['accrued']);
    }

    public function test_a_percentage_above_100_is_refused_at_origination(): void
    {
        $h = $this->h();
        $this->expectException(ServiceException::class);

        $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 25_000]);
    }

    public function test_a_fractional_penalty_is_refused_not_truncated(): void
    {
        $h = $this->h();
        $this->expectException(ServiceException::class);

        $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 5.5]);
    }

    public function test_a_fractional_cap_is_refused_rather_than_read_as_no_cap(): void
    {
        $h = $this->h();
        $this->expectException(ServiceException::class);

        $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000, 'penalty_cap' => '50.000']);
    }

    // ---- the cap --------------------------------------------------------------

    public function test_the_cap_holds_at_an_integer_however_many_days_pass(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, [
            'penalty_type' => 'percentage', 'late_payment_penalty' => 5,
            'penalty_cadence' => 'daily', 'penalty_cap' => 50_000,
        ]);

        // 17 late days at 5,000 a day would be 85,000. The cap stops it at 50,000.
        $h->clock->set('2026-12-30 09:00:00');
        $out = $h->loans->accruePenalties($id, '2026-12-30');

        self::assertSame(50_000, $out['penaltyCharged']);
        self::assertIsInt($out['penaltyCharged']);
        self::assertSame(50_000, (int) $this->row($h, $id)['penalty_charged']);

        // Months later, still exactly the cap.
        $h->clock->set('2027-03-30 09:00:00');
        $later = $h->loans->accruePenalties($id, '2027-03-30');
        self::assertSame(0, $later['accrued']);
        self::assertSame(50_000, $later['penaltyCharged']);
    }

    public function test_a_legacy_cap_that_is_not_a_plain_number_stops_the_fee_rather_than_removing_the_cap(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        // Turn the row into a v1 row whose cap is the Ugandan thousands separator v1 mangled.
        $h->db->execute(
            "UPDATE loans SET penalty_terms_version = 1, penalty_type = NULL, penalty_cadence = NULL, "
            . "penalty_grace_days = NULL, penalty_cap = NULL, late_payment_penalty = 5000, "
            . "late_penalty_config = :cfg WHERE id = :id",
            ['cfg' => '{"type":"fixed","apply":"once","gracePeriod":0,"cap":"50.000"}', 'id' => $id],
        );

        $h->clock->set('2026-12-20 09:00:00');
        $out = $h->loans->accruePenalties($id, '2026-12-20');

        self::assertSame(0, $out['accrued'], 'an unreadable cap must refuse the fee, never lift the cap');
        self::assertSame(1, (int) $this->row($h, $id)['needs_review']);
    }

    // ---- idempotence and grace ----------------------------------------------

    public function test_accrual_run_twice_on_one_day_charges_once(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 5, 'penalty_cadence' => 'daily']);

        $h->clock->set('2026-12-16 09:00:00');
        $first  = $h->loans->accruePenalties($id, '2026-12-16');
        $second = $h->loans->accruePenalties($id, '2026-12-16');

        self::assertSame(15_000, $first['accrued'], 'three late days at 5,000');
        self::assertSame(0, $second['accrued'], 'the same day again adds nothing');
        self::assertSame(15_000, (int) $this->row($h, $id)['penalty_charged']);
    }

    public function test_an_earlier_day_never_reverses_or_double_bills(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 5, 'penalty_cadence' => 'daily']);

        $h->clock->set('2026-12-16 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-16');

        // Asked about an earlier day after a later one: nothing is owed then, and nothing comes back.
        $earlier = $h->loans->accruePenalties($id, '2026-12-14');
        self::assertSame(0, $earlier['accrued']);
        self::assertSame(15_000, (int) $this->row($h, $id)['penalty_charged']);
    }

    public function test_grace_delays_the_fee_but_never_the_late_status(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000, 'penalty_grace_days' => 2]);

        // One day past due, inside the grace: late, and no fee.
        $h->clock->set('2026-12-14 09:00:00');
        $oneDay = $h->loans->accruePenalties($id, '2026-12-14');
        self::assertSame('late', $this->row($h, $id)['status'], 'the status ignores grace');
        self::assertSame(0, $oneDay['accrued'], 'the fee waits out the grace');

        // Two days past due: still inside the grace (2 − 2 = 0). Still no fee.
        $h->clock->set('2026-12-15 09:00:00');
        self::assertSame(0, $h->loans->accruePenalties($id, '2026-12-15')['accrued']);

        // Three days: the first fee falls due.
        $h->clock->set('2026-12-16 09:00:00');
        self::assertSame(5_000, $h->loans->accruePenalties($id, '2026-12-16')['accrued']);
    }

    public function test_a_paid_instalment_is_never_charged_and_a_fee_never_reverses(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        // The first instalment is paid in full before it falls due.
        $h->clock->set('2026-12-12 09:00:00');
        $h->loans->applyPayment($id, ['amount' => 366_666, 'paidOn' => '2026-12-12', 'id' => 1]);

        $h->clock->set('2026-12-20 09:00:00');
        self::assertSame(0, $h->loans->accruePenalties($id, '2026-12-20')['accrued'], 'the paid instalment owes no fee');
    }

    // ---- status is derived from the schedule ---------------------------------

    public function test_a_loan_becomes_late_from_its_schedule_not_from_a_button(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->clock->set('2026-12-13 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-13');
        self::assertSame('active', $this->row($h, $id)['status'], 'due today is not yet overdue');

        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-20');

        self::assertSame('late', $this->row($h, $id)['status']);
        self::assertSame(7, (int) $this->row($h, $id)['days_overdue']);
        $events = array_column($h->db->query('SELECT event_type FROM loan_timeline WHERE loan_id = :id', ['id' => $id]), 'event_type');
        self::assertContains('became_late', $events);
    }

    public function test_paying_the_overdue_instalment_brings_the_loan_current_and_says_so(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-20');
        self::assertSame('late', $this->row($h, $id)['status']);

        $h->loans->applyPayment($id, ['amount' => 366_666, 'paidOn' => '2026-12-20', 'id' => 7]);

        self::assertSame('active', $this->row($h, $id)['status']);
        self::assertNull($this->row($h, $id)['days_overdue']);
        $types = array_column($h->db->query('SELECT event_type FROM loan_timeline WHERE loan_id = :id', ['id' => $id]), 'event_type');
        self::assertContains('caught_up', $types);
    }

    // ---- allocation and reversal order ---------------------------------------

    public function test_allocation_fills_the_oldest_instalment_first(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->loans->applyPayment($id, ['amount' => 400_000, 'paidOn' => '2026-11-14', 'id' => 1]);

        $paid = array_map(static fn(array $l): int => (int) $l['paid_amount'], $this->lines($h, $id));
        self::assertSame([366_666, 33_334, 0], $paid, 'oldest filled first, then the next, then nothing');
    }

    public function test_reversal_takes_money_back_from_the_newest_instalment_first(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->loans->applyPayment($id, ['amount' => 400_000, 'paidOn' => '2026-11-14', 'id' => 1]);
        $second = $h->loans->applyPayment($id, ['amount' => 300_000, 'paidOn' => '2026-11-14', 'id' => 2]);
        self::assertSame(['amount' => 300_000, 'penaltyPart' => 0, 'loanPart' => 300_000], $second['applied']);

        $h->loans->reversePayment($id, ['amount' => 300_000, 'loanPart' => 300_000, 'penaltyPart' => 0, 'id' => 2]);

        $paid = array_map(static fn(array $l): int => (int) $l['paid_amount'], $this->lines($h, $id));
        self::assertSame([366_666, 33_334, 0], $paid, 'the newest money came back; the oldest instalment is untouched');
    }

    // ---- overpayment ----------------------------------------------------------

    public function test_an_overpayment_is_refused_and_every_figure_is_left_as_it_was(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);
        $before = $this->snapshot($h, $id);
        $revBefore = $h->currentRev();

        try {
            $h->loans->applyPayment($id, ['amount' => 1_100_001, 'paidOn' => '2026-11-14', 'id' => 1]);
            self::fail('an overpayment must be refused');
        } catch (ServiceException $e) {
            self::assertStringContainsString('1100000 UGX', $e->getMessage(), 'the sentence names the most that can be taken');
        }

        self::assertSame($before, $this->snapshot($h, $id), 'nothing moved');
        self::assertSame($revBefore, $h->currentRev(), 'the revision was returned with the rollback');
    }

    public function test_money_is_refused_as_a_float_never_truncated(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $this->expectException(ServiceException::class);
        $h->loans->applyPayment($id, ['amount' => 1000.5, 'paidOn' => '2026-11-14', 'id' => 1]);
    }

    public function test_a_payment_dated_in_the_future_or_before_the_loan_is_refused(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        foreach (['2026-11-20', '2026-11-01'] as $paidOn) {
            try {
                $h->loans->applyPayment($id, ['amount' => 1000, 'paidOn' => $paidOn, 'id' => 1]);
                self::fail("{$paidOn} must be refused");
            } catch (ServiceException) {
                // expected
            }
        }
        self::assertSame(0, (int) $this->row($h, $id)['paid_so_far']);
    }

    // ---- the fee is paid first ------------------------------------------------

    public function test_the_late_fee_is_settled_before_any_money_reaches_the_schedule(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-20');

        $out = $h->loans->applyPayment($id, ['amount' => 20_000, 'paidOn' => '2026-12-20', 'id' => 3]);

        self::assertSame(['amount' => 20_000, 'penaltyPart' => 5_000, 'loanPart' => 15_000], $out['applied']);
        self::assertSame(5_000, (int) $this->row($h, $id)['penalty_paid']);
        self::assertSame(15_000, (int) $this->row($h, $id)['paid_so_far']);
    }

    // ---- round trip ------------------------------------------------------------

    public function test_applying_then_reversing_returns_every_ledger_column_to_its_prior_value(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->accruePenalties($id, '2026-12-20');
        $before = $this->snapshot($h, $id);

        $out = $h->loans->applyPayment($id, ['amount' => 20_000, 'paidOn' => '2026-12-20', 'id' => 9]);
        self::assertNotSame($before, $this->snapshot($h, $id), 'the payment did move something');

        $h->loans->reversePayment($id, ['amount' => 20_000, 'id' => 9] + $out['applied']);

        self::assertSame($before, $this->snapshot($h, $id));
        self::assertSame(5_000, (int) $this->row($h, $id)['penalty_charged'], 'a reversal never reduces the fee charged');
    }

    public function test_a_reversal_whose_split_does_not_add_up_is_refused(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);
        $h->loans->applyPayment($id, ['amount' => 1000, 'paidOn' => '2026-11-14', 'id' => 1]);

        try {
            $h->loans->reversePayment($id, ['amount' => 1000, 'loanPart' => 5000, 'penaltyPart' => 0, 'id' => 1]);
            self::fail('a split that does not sum to the amount must be refused');
        } catch (ServiceException) {
            // expected
        }
        self::assertSame(1000, (int) $this->row($h, $id)['paid_so_far'], 'nothing was reversed');
    }

    public function test_a_payment_cannot_be_reversed_twice(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);
        $out = $h->loans->applyPayment($id, ['amount' => 1000, 'paidOn' => '2026-11-14', 'id' => 1]);
        $h->loans->reversePayment($id, ['amount' => 1000, 'id' => 1] + $out['applied']);

        $this->expectException(ServiceException::class);
        $h->loans->reversePayment($id, ['amount' => 1000, 'id' => 1] + $out['applied']);
    }

    // ---- the timeline and the revision ---------------------------------------

    public function test_every_change_writes_its_own_timeline_row_under_the_writes_revision(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->loans->applyPayment($id, ['amount' => 1000, 'paidOn' => '2026-11-14', 'id' => 42]);

        $events = $h->db->query(
            "SELECT event_type, description, rev FROM loan_timeline WHERE loan_id = :id AND event_type = 'payment_received'",
            ['id' => $id],
        );
        self::assertCount(1, $events);
        self::assertStringContainsString('Payment 42', (string) $events[0]['description']);
        self::assertSame($h->currentRev(), (int) $events[0]['rev']);
        self::assertSame($h->currentRev(), (int) $this->row($h, $id)['rev']);
    }

    public function test_a_no_op_accrual_takes_no_revision(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);
        $rev = $h->currentRev();

        $h->loans->accruePenalties($id, '2026-11-14');

        self::assertSame($rev, $h->currentRev(), 'nothing written, so no revision was issued and none leaked');
    }

    public function test_paying_the_whole_loan_marks_it_paid_and_leaves_a_timeline_line(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        $h->loans->applyPayment($id, ['amount' => 1_100_000, 'paidOn' => '2026-11-14', 'id' => 5]);

        self::assertSame('paid', $this->row($h, $id)['status']);
        self::assertSame(0, (int) $this->row($h, $id)['loan_balance']);
        $types = array_column($h->db->query('SELECT event_type FROM loan_timeline WHERE loan_id = :id', ['id' => $id]), 'event_type');
        self::assertContains('loan_paid', $types);
    }

    // ---- legacy rows -----------------------------------------------------------

    public function test_a_legacy_percentage_is_untrusted_accrues_nothing_and_is_flagged_once(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        // The exact v1 shape that caused the 250x: a pre-multiplied amount sitting where a rate belongs.
        $h->db->execute(
            "UPDATE loans SET penalty_terms_version = 1, penalty_type = NULL, penalty_cadence = NULL, "
            . "penalty_grace_days = NULL, penalty_cap = NULL, late_payment_penalty = 25000, "
            . "late_penalty_config = :cfg WHERE id = :id",
            ['cfg' => '{"type":"percentage","apply":"once","gracePeriod":0,"cap":null}', 'id' => $id],
        );

        $h->clock->set('2026-12-20 09:00:00');
        self::assertSame(0, $h->loans->accruePenalties($id, '2026-12-20')['accrued']);
        self::assertSame(0, (int) $this->row($h, $id)['penalty_charged']);
        self::assertSame(1, (int) $this->row($h, $id)['needs_review']);

        $h->loans->accruePenalties($id, '2026-12-20');
        $flags = $h->db->query(
            "SELECT id FROM loan_timeline WHERE loan_id = :id AND event_type = 'review_flagged'",
            ['id' => $id],
        );
        self::assertCount(1, $flags, 'flagged once, not on every run');
    }

    public function test_a_legacy_fixed_fee_is_trusted_and_read_as_the_amount_it_was_written_as(): void
    {
        $h  = $this->h();
        $id = $this->standard($h, ['penalty_type' => 'fixed', 'late_payment_penalty' => 5000]);

        $h->db->execute(
            "UPDATE loans SET penalty_terms_version = 1, penalty_type = NULL, penalty_cadence = NULL, "
            . "penalty_grace_days = NULL, penalty_cap = NULL, late_payment_penalty = 5000, "
            . "late_penalty_config = :cfg WHERE id = :id",
            ['cfg' => '{"type":"fixed","apply":"once","gracePeriod":0}', 'id' => $id],
        );

        $h->clock->set('2026-12-20 09:00:00');
        self::assertSame(5_000, $h->loans->accruePenalties($id, '2026-12-20')['accrued']);
    }

    // ---- honesty -----------------------------------------------------------------

    public function test_no_float_appears_in_any_figure_the_ledger_returns(): void
    {
        $h  = $this->h();
        $id = $this->fiveHundredThousand($h, ['penalty_type' => 'percentage', 'late_payment_penalty' => 5, 'penalty_cadence' => 'daily', 'penalty_cap' => 50_000]);

        $h->clock->set('2026-12-20 09:00:00');
        $accrued = $h->loans->accruePenalties($id, '2026-12-20');
        $applied = $h->loans->applyPayment($id, ['amount' => 20_000, 'paidOn' => '2026-12-20', 'id' => 1]);
        $reversed = $h->loans->reversePayment($id, ['amount' => 20_000, 'id' => 1] + $applied['applied']);

        self::assertNoFloat($accrued);
        self::assertNoFloat($applied);
        self::assertNoFloat($reversed);
    }

    public function test_a_fee_run_for_a_day_that_has_not_happened_or_a_malformed_day_is_refused(): void
    {
        $h  = $this->h();
        $id = $this->standard($h);

        foreach (['2026-11-15', '14/11/2026', '2026-02-30'] as $asOf) {
            try {
                $h->loans->accruePenalties($id, $asOf);
                self::fail("{$asOf} must be refused");
            } catch (ServiceException) {
                // expected
            }
        }
        self::assertSame(0, (int) $this->row($h, $id)['penalty_charged']);
    }

    public function test_the_arrears_status_still_names_the_derived_value(): void
    {
        $h = $this->h();

        self::assertSame('late', $h->loans->arrearsStatus());
    }
}
