<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

#[CoversClass(LoanService::class)]
final class LoanServiceTest extends TestCase
{
    private ?LoanHarness $h = null;

    protected function tearDown(): void
    {
        // Positively identified: the one file this test created.
        $this->h?->destroy();
        $this->h = null;
    }

    private function h(): LoanHarness
    {
        return $this->h ??= new LoanHarness();
    }

    public function test_giving_a_loan_writes_the_loan_its_schedule_and_its_timeline_under_one_rev(): void
    {
        $h   = $this->h();
        $out = $h->loans->create(LoanHarness::loanInput());

        // 1,000,000 at 10% is 1,100,000 owed. 1,100,000 over 3 is 366,666 with 2 left over.
        $loan = $out['loan'];
        self::assertSame('LN-01-000001', $loan['loan_number']);
        self::assertSame(1_100_000, (int) $loan['total_to_be_paid']);
        self::assertSame(1_100_000, (int) $loan['loan_balance'], 'a new loan owes its whole total');
        self::assertSame(0, (int) $loan['paid_so_far']);
        self::assertSame('active', $loan['status']);
        self::assertSame('2026-12-13', $loan['next_due_date'], 'the first instalment falls one period after the given date');
        self::assertSame('2027-02-13', $loan['due_date'], 'the loan ends with its last instalment');
        self::assertSame(950_000, (int) $loan['amount_given'], 'principal less the office charge');
        self::assertSame(1, (int) $loan['rev']);
        self::assertSame('server', $loan['device_id']);

        self::assertSame(
            [366_666, 366_666, 366_668],
            array_map(static fn(array $i): int => (int) $i['amount'], $out['schedule']),
            'the final instalment carries the rounding remainder',
        );
        foreach ($out['schedule'] as $row) {
            self::assertSame(1, (int) $row['rev'], 'every instalment takes the same rev as the loan');
            self::assertSame('unpaid', $row['status']);
        }

        self::assertCount(1, $out['timeline']);
        self::assertSame('loan_given', $out['timeline'][0]['event_type']);
        self::assertSame(1, (int) $out['timeline'][0]['rev']);

        self::assertSame(1, $h->currentRev(), 'the tenant revision counter advanced exactly once');
    }

    public function test_the_stored_schedule_sums_to_the_loan_total_exactly_for_awkward_figures(): void
    {
        $h = $this->h();

        // 0.3% of 1,000,000 is 3,000. Seven daily payments of 1,003,000 leave a remainder.
        $out = $h->loans->create(LoanHarness::loanInput([
            'interest_rate'      => '0.3',
            'payment_type'       => 'daily',
            'number_of_payments' => 7,
            'office_charge'      => 0,
        ]));

        $total = (int) $out['loan']['total_to_be_paid'];
        self::assertSame(1_003_000, $total);

        $sum = array_sum(array_map(static fn(array $i): int => (int) $i['amount'], $out['schedule']));
        self::assertSame($total, $sum, 'the instalments account for every shilling');

        $stored = $h->db->queryOne(
            'SELECT SUM(amount) AS s, COUNT(*) AS n FROM loan_installments WHERE loan_id = :id',
            ['id' => (int) $out['loan']['id']],
        );
        self::assertSame($total, (int) $stored['s'], 'and so do the rows actually on disk');
        self::assertSame(7, (int) $stored['n']);
    }

    public function test_an_illegal_transition_is_refused_and_writes_nothing(): void
    {
        $h    = $this->h();
        $loan = $h->loans->create(LoanHarness::loanInput());
        $id   = (int) $loan['loan']['id'];
        $rev  = $h->currentRev();

        // An active loan cannot be closed: it has to be paid first.
        try {
            $h->loans->close($id);
            self::fail('closing an active loan should be refused');
        } catch (ServiceException $e) {
            self::assertStringContainsString('active loan cannot become closed', $e->getMessage());
        }

        // Nor can it be marked paid while its balance is still owed.
        try {
            $h->loans->markPaid($id);
            self::fail('a loan with a balance should not be marked paid');
        } catch (ServiceException $e) {
            self::assertStringContainsString('still has a balance', $e->getMessage());
        }

        self::assertSame($rev, $h->currentRev(), 'a refused move takes no revision');
        self::assertSame('active', $h->loans->show($id)['loan']['status'], 'and changes nothing');
        self::assertCount(1, $h->loans->show($id)['timeline'], 'and records nothing');
    }

    public function test_a_loan_becomes_late_only_once_its_instalment_is_actually_overdue(): void
    {
        $h  = $this->h();
        $id = (int) $h->loans->create(LoanHarness::loanInput())['loan']['id'];

        // Next instalment is 13 December. On 14 November it is not overdue.
        try {
            $h->loans->markLate($id);
            self::fail('an instalment not yet due cannot make a loan late');
        } catch (ServiceException $e) {
            self::assertStringContainsString('not yet overdue', $e->getMessage());
        }

        $h->clock->set('2026-12-20 09:00:00');
        $late = $h->loans->markLate($id);

        self::assertSame('late', $late['loan']['status']);
        self::assertSame(7, (int) $late['loan']['days_overdue']);
        self::assertSame('became_late', end($late['timeline'])['event_type']);

        try {
            $h->loans->cure($id);
            self::fail('a loan whose instalment is still overdue cannot be brought current');
        } catch (ServiceException $e) {
            self::assertStringContainsString('still overdue', $e->getMessage());
        }
    }

    public function test_a_tombstoned_loan_disappears_from_listings_and_lookups(): void
    {
        $h    = $this->h();
        $keep = (int) $h->loans->create(LoanHarness::loanInput(['customer_name' => 'Keep Me']))['loan']['id'];
        $gone = (int) $h->loans->create(LoanHarness::loanInput(['customer_name' => 'Delete Me']))['loan']['id'];

        self::assertSame(2, $h->loans->list([])['total']);

        $rev = $h->currentRev();
        $h->loans->delete($gone);

        self::assertSame($rev + 1, $h->currentRev(), 'the tombstone takes a new rev so handsets learn of it');

        $listing = $h->loans->list([]);
        self::assertSame(1, $listing['total']);
        self::assertSame([$keep], array_map(static fn(array $r): int => (int) $r['id'], $listing['data']));

        try {
            $h->loans->show($gone);
            self::fail('a deleted loan should not be found');
        } catch (ServiceException $e) {
            self::assertStringContainsString('was not found', $e->getMessage());
        }

        // The row is still there, tombstoned, with its schedule and history travelling with it.
        $row = $h->db->queryOne('SELECT deleted_at, rev FROM loans WHERE id = :id', ['id' => $gone]);
        self::assertNotNull($row['deleted_at']);
        self::assertSame($rev + 1, (int) $row['rev']);
        self::assertSame(
            0,
            (int) $h->db->queryOne(
                'SELECT COUNT(*) AS n FROM loan_installments WHERE loan_id = :id AND deleted_at IS NULL',
                ['id' => $gone],
            )['n'],
        );
    }

    public function test_a_loan_with_money_against_it_cannot_be_deleted(): void
    {
        $h  = $this->h();
        $id = (int) $h->loans->create(LoanHarness::loanInput())['loan']['id'];

        // The payments ledger is another module. Here we only simulate its effect on the row.
        $h->db->execute('UPDATE loans SET paid_so_far = 100000, loan_balance = 1000000 WHERE id = :id', ['id' => $id]);

        try {
            $h->loans->delete($id);
            self::fail('a loan with payments against it is evidence and must not be deleted');
        } catch (ServiceException $e) {
            self::assertStringContainsString('cannot be deleted', $e->getMessage());
        }

        self::assertSame(100_000, (int) $h->loans->show($id)['loan']['paid_so_far']);
    }

    public function test_an_update_keeps_the_terms_and_the_ledger_figures_and_takes_a_rev(): void
    {
        $h  = $this->h();
        $id = (int) $h->loans->create(LoanHarness::loanInput())['loan']['id'];

        // The ledger has recorded a payment since the loan was read. The web save must not overwrite it.
        $h->db->execute('UPDATE loans SET paid_so_far = 250000, loan_balance = 850000 WHERE id = :id', ['id' => $id]);

        $rev = $h->currentRev();
        $out = $h->loans->update($id, ['notes' => 'Customer prefers Saturday visits', 'field_officer_id' => 9]);

        self::assertSame($rev + 1, $h->currentRev());
        self::assertSame('Customer prefers Saturday visits', $out['loan']['notes']);
        self::assertSame(9, (int) $out['loan']['field_officer_id']);
        self::assertSame(250_000, (int) $out['loan']['paid_so_far'], 'ledger-owned columns are not written back');
        self::assertSame(850_000, (int) $out['loan']['loan_balance']);
        self::assertSame('loan_amended', end($out['timeline'])['event_type']);

        try {
            $h->loans->update($id, ['loan_amount' => 5_000_000]);
            self::fail('the principal is part of the agreement and cannot be edited');
        } catch (ServiceException $e) {
            self::assertStringContainsString('cannot be changed', $e->getMessage());
        }
    }

    public function test_listings_filter_by_status_branch_officer_and_overdue(): void
    {
        $h = $this->h();

        $a = (int) $h->loans->create(LoanHarness::loanInput(['branch_id' => 1, 'field_officer_id' => 7]))['loan']['id'];
        $h->loans->create(LoanHarness::loanInput(['branch_id' => 2, 'field_officer_id' => 8, 'customer_id' => 43]));

        self::assertSame(1, $h->loans->list(['branch_id' => 1])['total']);
        self::assertSame(1, $h->loans->list(['field_officer_id' => 8])['total']);
        self::assertSame(2, $h->loans->list(['status' => 'active,late'])['total']);
        self::assertSame(0, $h->loans->list(['overdue' => true])['total'], 'nothing is overdue on the day it was given');

        $h->clock->set('2026-12-20 09:00:00');
        self::assertSame(2, $h->loans->list(['overdue' => 'true'])['total'], 'both have an instalment past due');

        $h->loans->markLate($a);
        self::assertSame(1, $h->loans->list(['status' => 'late'])['total']);
    }

    public function test_the_ledger_rule_holds_a_schedule_is_planned_not_recomputed(): void
    {
        $h = $this->h();
        $id = (int) $h->loans->create(LoanHarness::loanInput())['loan']['id'];

        // Ledger has settled instalment 1 in full. The schedule must still show it as planned, untouched.
        $before = $h->loans->show($id)['schedule'];
        $h->db->execute('UPDATE loans SET paid_so_far = 366666, paid_installments = 1 WHERE id = :id', ['id' => $id]);
        $after = $h->loans->show($id);

        self::assertSame($before, $after['schedule'], 'the schedule is not rewritten to match payments');
        self::assertSame(366_666, (int) $after['loan']['paid_so_far'], 'the balance is read as the ledger left it');
        self::assertSame(1, (int) $after['loan']['paid_installments']);
    }

    public function test_a_flagged_loan_is_cleared_only_by_a_note_and_only_once_flagged(): void
    {
        $h  = $this->h();
        $id = (int) $h->loans->create(LoanHarness::loanInput())['loan']['id'];

        try {
            $h->loans->clearReview($id, 'nothing to clear');
            self::fail('clearing a review that was never raised should be refused');
        } catch (ServiceException $e) {
            self::assertStringContainsString('not flagged', $e->getMessage());
        }

        $flagged = $h->loans->flagForReview($id, 'Ledger shows 2 payments, schedule shows 1');
        self::assertSame(1, (int) $flagged['loan']['needs_review']);

        $cleared = $h->loans->clearReview($id, 'Checked the receipts; the schedule is wrong');
        self::assertSame(0, (int) $cleared['loan']['needs_review']);
        self::assertSame('review_cleared', end($cleared['timeline'])['event_type']);
    }
}
