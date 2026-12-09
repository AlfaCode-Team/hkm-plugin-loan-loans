<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

/**
 * The quote is the number the customer is shown before a loan is given. It must
 * be the SAME arithmetic loan creation runs, and it must write nothing.
 */
#[CoversClass(LoanService::class)]
final class LoanQuoteTest extends TestCase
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

    /** @return array<string, int> */
    private function footprint(LoanHarness $h): array
    {
        $count = static fn(string $table): int => (int) $h->db->queryOne("SELECT COUNT(*) AS n FROM {$table}")['n'];

        return [
            'loans'        => $count('loans'),
            'installments' => $count('loan_installments'),
            'timeline'     => $count('loan_timeline'),
            'rev'          => $h->currentRev(),
        ];
    }

    /** @return list<array{0: array<string, mixed>}> */
    public static function scenarios(): array
    {
        return [
            'monthly, 10% with office charge' => [LoanHarness::loanInput()],
            'daily, awkward remainder'        => [LoanHarness::loanInput([
                'interest_rate' => '0.3', 'payment_type' => 'daily', 'number_of_payments' => 7, 'office_charge' => 0,
            ])],
            'weekly, fractional rate'         => [LoanHarness::loanInput([
                'interest_rate' => '12.5', 'payment_type' => 'weekly', 'number_of_payments' => 9, 'loan_amount' => 777_777,
            ])],
            'monthly from 31 January'         => [LoanHarness::loanInput([
                'given_date' => '2027-01-31', 'number_of_payments' => 4, 'interest_rate' => '7',
            ])],
            'explicit total overrides rate'   => [LoanHarness::loanInput([
                'total_to_be_paid' => 1_234_567, 'number_of_payments' => 5,
            ])],
        ];
    }

    public function test_the_quoted_schedule_is_identical_to_the_schedule_loan_creation_writes(): void
    {
        $h = $this->h();

        foreach (self::scenarios() as $name => [$input]) {
            $quote = $h->loans->quote($input);

            // Creating the SAME inputs must produce the same plan line by line.
            $created = $h->loans->create($input);

            self::assertSame(
                (int) $created['loan']['total_to_be_paid'],
                $quote['total_to_be_paid'],
                "{$name}: total repayable",
            );
            self::assertSame(
                (int) $created['loan']['total_to_be_paid'] - (int) $created['loan']['loan_amount'],
                $quote['interest'],
                "{$name}: interest",
            );
            self::assertSame($created['loan']['due_date'], $quote['due_date'], "{$name}: final due date");
            self::assertSame($created['loan']['next_due_date'], $quote['first_due_date'], "{$name}: first due date");

            self::assertCount(count($created['schedule']), $quote['schedule'], "{$name}: instalment count");
            foreach ($created['schedule'] as $i => $row) {
                self::assertSame((int) $row['installment_number'], $quote['schedule'][$i]['installment_number'], "{$name}: #{$i} number");
                self::assertSame((int) $row['amount'], $quote['schedule'][$i]['amount'], "{$name}: #{$i} amount");
                self::assertSame($row['due_date'], $quote['schedule'][$i]['due_date'], "{$name}: #{$i} due date");
            }
        }
    }

    public function test_the_quote_totals_are_whole_shillings_and_sum_exactly(): void
    {
        $quote = $this->h()->loans->quote(LoanHarness::loanInput([
            'interest_rate' => '0.3', 'payment_type' => 'daily', 'number_of_payments' => 7, 'office_charge' => 0,
        ]));

        self::assertSame(1_003_000, $quote['total_to_be_paid']);
        self::assertSame(3_000, $quote['interest']);
        self::assertSame(
            $quote['total_to_be_paid'],
            array_sum(array_column($quote['schedule'], 'amount')),
            'the instalments sum to the total repayable, to the shilling',
        );
        foreach ($quote['schedule'] as $line) {
            self::assertIsInt($line['amount'], 'money is integer UGX, never float');
        }
    }

    public function test_the_quote_reports_amount_given_net_of_office_charge(): void
    {
        $quote = $this->h()->loans->quote(LoanHarness::loanInput());

        self::assertSame(1_000_000, $quote['loan_amount']);
        self::assertSame(50_000, $quote['office_charge']);
        self::assertSame(950_000, $quote['amount_given']);
        self::assertSame(1_100_000, $quote['total_to_be_paid']);
    }

    public function test_quoting_writes_nothing_and_consumes_no_id_or_revision(): void
    {
        $h      = $this->h();
        $before = $this->footprint($h);

        $h->loans->quote(LoanHarness::loanInput());
        $h->loans->quote(LoanHarness::loanInput(['payment_type' => 'weekly']));

        self::assertSame($before, $this->footprint($h), 'no row, no timeline event, no revision');

        // The next real loan gets the id it would have got with no quote at all.
        $created = $h->loans->create(LoanHarness::loanInput());
        self::assertSame(
            \Plugins\LoanLoans\Infrastructure\Persistence\LegacyIdAllocator::serverFloor(),
            (int) $created['loan']['id'],
            'the first server id is the shard floor, exactly as with no quote made',
        );
        self::assertSame('LN-01-000001', $created['loan']['loan_number']);
        self::assertSame(1, (int) $created['loan']['rev']);
    }

    public function test_a_quote_without_an_amount_is_refused(): void
    {
        $input = LoanHarness::loanInput();
        unset($input['loan_amount']);

        $this->expectException(ServiceException::class);
        $this->h()->loans->quote($input);
    }

    public function test_a_float_amount_is_refused_never_truncated(): void
    {
        $this->expectException(ServiceException::class);
        $this->h()->loans->quote(LoanHarness::loanInput(['loan_amount' => 1000.5]));
    }

    public function test_an_impossible_term_is_refused_with_the_domain_message(): void
    {
        $this->expectException(ServiceException::class);
        $this->h()->loans->quote(LoanHarness::loanInput(['number_of_payments' => 0]));
    }
}
