<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Application\Services\LoanService;
use Tests\Unit\Plugins\LoanLoans\Support\LoanHarness;

/**
 * Free-text search and the given-date range on the loan listing.
 */
#[CoversClass(LoanService::class)]
final class LoanSearchTest extends TestCase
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
    private function give(string $name, string $date, array $extra = []): array
    {
        $out = $this->h()->loans->create(LoanHarness::loanInput($extra + [
            'customer_name' => $name,
            'given_date'    => $date,
        ]));

        return ['number' => (string) $out['loan']['loan_number'], 'id' => (int) $out['loan']['id']];
    }

    public function test_free_text_matches_the_customer_name_and_the_loan_number_case_insensitively(): void
    {
        $h     = $this->h();
        $nakato = $this->give('Aminah Nakato', '2026-11-13', ['customer_id' => 42]);
        $okello = $this->give('Juma Okello', '2026-11-13', ['customer_id' => 43]);

        $byName = $h->loans->list(['q' => 'NAKA']);
        self::assertSame(1, $byName['total'], 'a partial, differently-cased name finds the loan');
        self::assertSame([$nakato['id']], array_map(static fn(array $r): int => (int) $r['id'], $byName['data']));

        $byNumber = $h->loans->list(['q' => $okello['number']]);
        self::assertSame(1, $byNumber['total'], 'a typed loan number finds the loan');
        self::assertSame($okello['id'], (int) $byNumber['data'][0]['id']);

        self::assertSame(0, $h->loans->list(['q' => 'nobody-by-this-name'])['total']);
    }

    public function test_a_percent_or_underscore_in_the_term_is_matched_literally_not_as_a_wildcard(): void
    {
        $h = $this->h();
        $this->give('Aminah Nakato', '2026-11-13');
        $this->give('Juma Okello', '2026-11-13', ['customer_id' => 43]);

        // Neither name contains a percent sign or an underscore. Unescaped,
        // '%' would match every row and '_' every row with a 1-char gap.
        self::assertSame(0, $h->loans->list(['q' => '%'])['total'], 'a percent sign is not a wildcard');
        self::assertSame(0, $h->loans->list(['q' => '_'])['total'], 'an underscore is not a wildcard');
        self::assertSame(0, $h->loans->list(['q' => 'Na%to'])['total'], 'a percent sign inside a term is literal');
    }

    public function test_the_given_date_range_is_inclusive_at_both_ends(): void
    {
        $h = $this->h();
        $this->give('Aminah Nakato', '2026-11-01', ['customer_id' => 42]);
        $this->give('Juma Okello', '2026-11-13', ['customer_id' => 43]);
        $this->give('Ruth Akello', '2026-11-30', ['customer_id' => 44]);

        self::assertSame(3, $h->loans->list(['from' => '2026-11-01', 'to' => '2026-11-30'])['total']);
        self::assertSame(2, $h->loans->list(['from' => '2026-11-13'])['total']);
        self::assertSame(2, $h->loans->list(['to' => '2026-11-13'])['total']);
        self::assertSame(1, $h->loans->list(['from' => '2026-11-13', 'to' => '2026-11-13'])['total']);
    }

    public function test_a_search_composes_with_the_status_filter_and_the_total_counts_only_what_matches(): void
    {
        $h = $this->h();
        $this->give('Aminah Nakato', '2026-11-13', ['customer_id' => 42]);
        $this->give('Aminah Nakato', '2026-11-13', ['customer_id' => 42, 'branch_id' => 2]);
        $this->give('Juma Okello', '2026-11-13', ['customer_id' => 43]);

        $page = $h->loans->list(['q' => 'nakato', 'branch_id' => 2, 'per_page' => 1]);

        self::assertSame(1, $page['total']);
        self::assertCount(1, $page['data']);
        self::assertSame(2, (int) $page['data'][0]['branch_id']);
    }

    public function test_a_malformed_given_date_is_refused_rather_than_silently_ignored(): void
    {
        $h = $this->h();
        $this->give('Aminah Nakato', '2026-11-13');

        try {
            $h->loans->list(['from' => '13/11/2026']);
            self::fail('a range that was silently dropped would show the wrong loans');
        } catch (ServiceException $e) {
            self::assertStringContainsString('from', $e->getMessage());
        }
    }
}
