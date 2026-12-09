<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanInput;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

/**
 * v1's `period` window on the loan listing, and `search` as the v1 name for
 * the free-text term. The harness clock is Saturday 14 Nov 2026, 12:00 Kampala.
 */
#[CoversClass(LoanService::class)]
#[CoversClass(LoanInput::class)]
final class LoanListParamsTest extends TestCase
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

    /** @return array{number: string, id: int} */
    private function give(string $name, string $date, int $customerId): array
    {
        $out = $this->h()->loans->create(LoanHarness::loanInput([
            'customer_id'   => $customerId,
            'customer_name' => $name,
            'given_date'    => $date,
        ]));

        return ['number' => (string) $out['loan']['loan_number'], 'id' => (int) $out['loan']['id']];
    }

    /**
     * @param array<string, mixed> $query
     * @return list<int>
     */
    private function ids(array $query): array
    {
        return array_map(
            static fn(array $r): int => (int) $r['id'],
            $this->h()->loans->list($query)['data'],
        );
    }

    // -- period -------------------------------------------------------------

    public function test_period_today_is_the_kampala_day(): void
    {
        $today     = $this->give('Today Loan', '2026-11-14', 1);
        $this->give('Yesterday Loan', '2026-11-13', 2);

        self::assertSame([$today['id']], $this->ids(['period' => 'today']));
    }

    public function test_period_week_starts_on_the_monday_as_v1_does(): void
    {
        // 14 Nov 2026 is a Saturday, so this week began on Monday 9 Nov.
        $this->give('Sunday Before', '2026-11-08', 1);
        $monday = $this->give('Monday', '2026-11-09', 2);

        // v1's week window has no upper bound ("on or after Monday"), so a loan
        // dated after today is still inside it. Pinned on purpose.
        $future = $this->give('Future', '2026-11-16', 3);

        self::assertSame([$future['id'], $monday['id']], $this->ids(['period' => 'week']));
    }

    public function test_period_month_is_the_calendar_month_at_both_ends(): void
    {
        $this->give('October', '2026-10-31', 1);
        $first = $this->give('First', '2026-11-01', 2);
        $last  = $this->give('Last', '2026-11-30', 3);
        $this->give('December', '2026-12-01', 4);

        self::assertSame([$last['id'], $first['id']], $this->ids(['period' => 'month']));
    }

    public function test_period_all_and_no_period_are_the_same_unfiltered_list(): void
    {
        $this->give('A', '2026-10-01', 1);
        $this->give('B', '2026-11-14', 2);

        self::assertCount(2, $this->ids(['period' => 'all']));
        self::assertCount(2, $this->ids([]));
    }

    public function test_an_explicit_from_to_range_wins_over_period(): void
    {
        $this->give('Today Loan', '2026-11-14', 1);
        $older = $this->give('Older Loan', '2026-11-02', 2);

        self::assertSame(
            [$older['id']],
            $this->ids(['period' => 'today', 'from' => '2026-11-01', 'to' => '2026-11-10']),
            'a from/to range is the window; period is ignored',
        );
    }

    public function test_an_unknown_period_is_refused_rather_than_ignored(): void
    {
        try {
            $this->h()->loans->list(['period' => 'yesterday']);
            self::fail('an unknown window must not silently list everything');
        } catch (ServiceException $e) {
            self::assertStringContainsString('period', $e->getMessage());
        }
    }

    // -- search as an alias of q -------------------------------------------

    public function test_search_finds_what_q_finds(): void
    {
        $nakato = $this->give('Aminah Nakato', '2026-11-13', 1);
        $this->give('Juma Okello', '2026-11-13', 2);

        self::assertSame([$nakato['id']], $this->ids(['search' => 'NAKA']));
    }

    public function test_when_q_and_search_both_arrive_a_non_blank_q_wins(): void
    {
        $this->give('Aminah Nakato', '2026-11-13', 1);
        $okello = $this->give('Juma Okello', '2026-11-13', 2);

        self::assertSame([$okello['id']], $this->ids(['q' => 'okello', 'search' => 'nakato']));
    }

    public function test_a_blank_q_hands_over_to_search(): void
    {
        $nakato = $this->give('Aminah Nakato', '2026-11-13', 1);
        $this->give('Juma Okello', '2026-11-13', 2);

        self::assertSame([$nakato['id']], $this->ids(['q' => '   ', 'search' => 'nakato']));
    }
}
