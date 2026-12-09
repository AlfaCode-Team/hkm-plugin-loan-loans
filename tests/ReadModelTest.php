<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

/**
 * The four read models, through the real service on the real driver.
 *
 * The ledger that moves `paid_amount` is another module, so where a test needs
 * money against a line it writes the column directly, the way the ledger would.
 */
#[CoversClass(LoanService::class)]
final class ReadModelTest extends TestCase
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

    /** Give the standard loan: 3 monthly instalments due 13 Dec, 13 Jan, 13 Feb. */
    private function giveLoan(LoanHarness $h, int $customerId = 42): int
    {
        return (int) $h->loans->create(LoanHarness::loanInput(['customer_id' => $customerId]))['loan']['id'];
    }

    private function ledgerPays(LoanHarness $h, int $loanId, int $number, int $amount): void
    {
        $h->db->execute(
            'UPDATE loan_installments SET paid_amount = :paid WHERE loan_id = :loan AND installment_number = :n',
            ['paid' => $amount, 'loan' => $loanId, 'n' => $number],
        );
    }

    private function ledgerSets(LoanHarness $h, int $loanId, array $columns): void
    {
        $sets = [];
        $params = ['loan' => $loanId];
        foreach ($columns as $column => $value) {
            $sets[]          = "{$column} = :{$column}";
            $params[$column] = $value;
        }

        $h->db->execute('UPDATE loans SET ' . implode(', ', $sets) . ' WHERE id = :loan', $params);
    }

    public function test_an_instalment_status_comes_from_the_money_not_from_the_stored_column(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);

        // The stored column says 'paid' on a line that has nothing against it,
        // and says 'unpaid' on a line that is part paid. Neither is trusted.
        $this->ledgerPays($h, $id, 1, 100_000);
        $h->db->execute(
            "UPDATE loan_installments SET status = 'paid' WHERE loan_id = :loan AND installment_number = 2",
            ['loan' => $id],
        );

        $lines = $h->loans->installments($id);

        self::assertSame('partial', $lines[0]['status'], 'part paid, not yet due');
        self::assertSame(100_000, $lines[0]['paidAmount']);
        self::assertSame(266_666, $lines[0]['leftToPay']);
        self::assertSame('unpaid', $lines[1]['status'], 'the stored "paid" is ignored when nothing is paid');
        self::assertSame(366_666, $lines[1]['leftToPay']);
        self::assertNull($lines[1]['paidDate']);
    }

    public function test_an_instalment_is_overdue_only_strictly_after_its_due_date(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);

        $h->clock->set('2026-12-13 09:00:00');
        self::assertSame('unpaid', $h->loans->installments($id)[0]['status'], 'due today is not overdue');

        $h->clock->set('2026-12-14 09:00:00');
        self::assertSame('overdue', $h->loans->installments($id)[0]['status'], 'a day late is overdue');
    }

    public function test_a_part_paid_overdue_line_reports_overdue_and_keeps_what_was_paid(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);
        $this->ledgerPays($h, $id, 1, 100_000);

        $h->clock->set('2026-12-20 09:00:00');
        $line = $h->loans->installments($id)[0];

        self::assertSame('overdue', $line['status']);
        self::assertSame(100_000, $line['paidAmount']);
        self::assertSame(266_666, $line['leftToPay']);
    }

    public function test_the_schedule_is_returned_in_instalment_order_with_camel_case_keys(): void
    {
        $h    = $this->h();
        $id   = $this->giveLoan($h);
        $rows = $h->loans->installments($id);

        self::assertSame([1, 2, 3], array_column($rows, 'installmentNumber'));
        self::assertSame(['id', 'loanId', 'installmentNumber', 'dueDate', 'amount', 'status', 'paidDate', 'paidAmount', 'leftToPay'], array_keys($rows[0]));
        self::assertSame($id, $rows[0]['loanId']);
        self::assertSame('2026-12-13', $rows[0]['dueDate']);
    }

    public function test_the_timeline_is_newest_first_and_carries_what_each_event_moved(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);

        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->markLate($id);

        $events = $h->loans->timeline($id);

        self::assertSame(['became_late', 'loan_given'], array_column($events, 'eventType'));
        self::assertSame('2026-12-20 09:00:00', $events[0]['eventDate']);
        self::assertNull($events[0]['amount']);
        self::assertSame(1_100_000, $events[1]['balanceAfter'], 'the given event records the whole total as owed');
        self::assertSame(950_000, $events[1]['amount'], 'and the cash that left: principal less the office charge');
        self::assertSame($id, $events[0]['loanId']);
    }

    public function test_the_position_suggests_exactly_what_the_collection_list_totals_for_the_loan(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);
        $this->ledgerPays($h, $id, 1, 100_000);
        $this->ledgerSets($h, $id, ['penalty_charged' => 5_000, 'penalty_paid' => 1_000]);

        $h->clock->set('2026-12-20 09:00:00');
        $p = $h->loans->position($id);

        // The reports plugin's AMOUNT_DUE for this loan, computed the way its
        // collection list computes it: unpaid due instalments plus unpaid fee.
        $today = '2026-12-20';
        $due   = $h->db->queryOne(
            'SELECT COALESCE(SUM(CASE WHEN i.due_date <= :today AND i.paid_amount < i.amount'
            . ' THEN i.amount - i.paid_amount ELSE 0 END), 0) AS n'
            . ' FROM loan_installments i WHERE i.loan_id = :loan AND i.deleted_at IS NULL',
            ['today' => $today, 'loan' => $id],
        );
        $listed = (int) $due['n'] + max(0, 5_000 - 1_000);

        self::assertSame(270_666, $p['suggestedPayment']);
        self::assertSame($listed, $p['suggestedPayment'], 'the list and the prefill agree');
        self::assertSame(266_666, $p['dueNowAmount']);
        self::assertSame(4_000, $p['penaltyOutstanding']);
        self::assertTrue($p['isBehind']);
        self::assertSame('2026-12-13', $p['dueInstalments'][0]['dueDate']);
        self::assertTrue($p['dueInstalments'][0]['overdue']);
    }

    public function test_the_position_owes_nothing_early_and_includes_todays_instalment_on_its_day(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);

        $h->clock->set('2026-11-20 09:00:00');
        $early = $h->loans->position($id);
        self::assertSame(0, $early['suggestedPayment']);
        self::assertSame(366_666, $early['upcomingAmount']);
        self::assertSame('2026-12-13', $early['upcomingDueDate']);
        self::assertFalse($early['isBehind']);

        $h->clock->set('2026-12-13 09:00:00');
        $due = $h->loans->position($id);
        self::assertSame(366_666, $due['suggestedPayment'], 'due today, so owed today');
        self::assertFalse($due['dueInstalments'][0]['overdue']);
        self::assertSame(0, $due['upcomingAmount'], 'nothing merely offered once something is due');
    }

    public function test_a_loan_the_collection_list_would_not_show_has_nothing_to_suggest(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);
        $this->ledgerSets($h, $id, ['status' => 'closed']);

        $h->clock->set('2026-12-20 09:00:00');
        $p = $h->loans->position($id);

        self::assertSame(0, $p['suggestedPayment']);
        self::assertSame([], $p['dueInstalments']);
    }

    public function test_a_fully_paid_loan_is_cleared_and_ahead_of_nothing(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);
        foreach ([[1, 366_666], [2, 366_666], [3, 366_668]] as [$n, $amount]) {
            $this->ledgerPays($h, $id, $n, $amount);
        }
        $this->ledgerSets($h, $id, ['status' => 'paid', 'loan_balance' => 0]);

        $h->clock->set('2026-12-20 09:00:00');
        $p = $h->loans->position($id);

        self::assertTrue($p['isCleared']);
        self::assertSame(0, $p['suggestedPayment']);
        self::assertSame(3, $p['paidInstallments']);
        self::assertSame(0, $p['finalInstalment']);
        self::assertFalse($p['isBehind']);
    }

    public function test_eligibility_refuses_a_second_open_loan_and_allows_one_once_the_first_is_settled(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h, 42);

        $blocked = $h->loans->eligibility(['customer_id' => '42']);
        self::assertFalse($blocked['canBorrow']);
        self::assertSame($id, (int) $blocked['openLoan']['id']);
        self::assertStringContainsString('LN-01-000001', (string) $blocked['reason']);
        self::assertFalse($blocked['cashChecked'], 'the drawer is not visible from here, and says so');

        $this->ledgerSets($h, $id, ['status' => 'paid', 'loan_balance' => 0]);

        $free = $h->loans->eligibility(['customer_id' => 42]);
        self::assertTrue($free['canBorrow']);
        self::assertNull($free['openLoan']);
        self::assertNull($free['reason']);
    }

    public function test_eligibility_is_per_customer_and_a_late_loan_still_blocks(): void
    {
        $h = $this->h();
        $this->giveLoan($h, 42);
        $h->clock->set('2026-12-20 09:00:00');
        $h->loans->markLate((int) $h->db->queryOne('SELECT id FROM loans WHERE customer_id = 42')['id']);

        self::assertFalse($h->loans->eligibility(['customer_id' => 42])['canBorrow'], 'late counts as open');
        self::assertTrue($h->loans->eligibility(['customer_id' => 99])['canBorrow'], 'another customer is unaffected');
    }

    public function test_eligibility_echoes_a_requested_amount_and_refuses_one_that_is_not_positive(): void
    {
        $h = $this->h();

        self::assertSame(5_000, $h->loans->eligibility(['customer_id' => 7, 'amount' => '5000'])['amount']);
        self::assertNull($h->loans->eligibility(['customer_id' => 7])['amount']);

        $this->expectException(ServiceException::class);
        $h->loans->eligibility(['customer_id' => 7, 'amount' => 0]);
    }

    public function test_the_read_models_refuse_an_unknown_loan_and_a_deleted_one_alike(): void
    {
        $h  = $this->h();
        $id = $this->giveLoan($h);
        $h->loans->delete($id);

        foreach (['installments', 'timeline', 'position'] as $method) {
            try {
                $h->loans->{$method}($id);
                self::fail("{$method} must refuse a tombstoned loan");
            } catch (ServiceException) {
                self::assertTrue(true);
            }
        }

        self::assertTrue($h->loans->eligibility(['customer_id' => 42])['canBorrow'], 'a deleted loan no longer blocks');

        $this->expectException(ServiceException::class);
        $h->loans->position(999_999);
    }
}
