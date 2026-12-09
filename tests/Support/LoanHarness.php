<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanLoans\Application\Services\LoanLedger;
use Plugins\LoanLoans\Application\Services\LoanService;
use Plugins\LoanLoans\Infrastructure\Persistence\LegacyIdAllocator;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanInstallmentRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanTimelineRepository;
use Plugins\LoanSync\Infrastructure\Persistence\RevisionRepository;
use Tests\Unit\Plugins\LoanLoans\Support\TestDatabase;

/**
 * A real tenant database on disk, migrated by the real runner, behind the real
 * adapter, with the real services wired exactly as Provider wires them.
 */
final class LoanHarness
{
    public readonly DatabasePort $db;
    public readonly LoanService $loans;
    public readonly FixedClock $clock;
    public readonly TestDatabase $database;

    public function __construct(string $userId = 'user-1', string $now = '2026-11-14 09:00:00')
    {
        // SQLite unless HKM_TEST_DB says otherwise. The same tests then run
        // against MySQL, PostgreSQL or SQL Server without a second suite.
        //
        // The schema is assembled from the PLUGINS that own each table, so
        // this suite tests against the same migrations a deployment runs.
        $this->database = TestDatabase::provision('loan_loans', [
            \Plugins\LoanSync\Provider::class,
            \Plugins\LoanLoans\Provider::class,
        ]);
        $this->db    = $this->database->port;
        $this->clock = new FixedClock(new \DateTimeImmutable($now));

        $this->loans = new LoanService(
            loans:        new LoanRepository($this->db),
            installments: new LoanInstallmentRepository($this->db),
            timeline:     new LoanTimelineRepository($this->db),
            ids:          new LegacyIdAllocator($this->db),
            revisions:    new RevisionRepository($this->db),
            transaction:  new TransactionManager($this->db),
            clock:        $this->clock,
            identity:     new Identity(
                userId: $userId,
                tenantId: 'tenant-test',
                roles: ['officer'],
                permissions: [],
                tokenType: 'jwt',
            ),
            ledger:       new LoanLedger(
                loans:        new LoanRepository($this->db),
                installments: new LoanInstallmentRepository($this->db),
                timeline:     new LoanTimelineRepository($this->db),
                ids:          new LegacyIdAllocator($this->db),
                revisions:    new RevisionRepository($this->db),
                transaction:  new TransactionManager($this->db),
                clock:        $this->clock,
                identity:     new Identity(
                    userId: $userId,
                    tenantId: 'tenant-test',
                    roles: ['officer'],
                    permissions: [],
                    tokenType: 'jwt',
                ),
            ),
        );
    }

    /**
     * A valid loan request. Overrides replace single keys.
     *
     * @param  array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function loanInput(array $overrides = []): array
    {
        return $overrides + [
            'customer_id'        => 42,
            'customer_name'      => 'Aminah Nakato',
            'branch_id'          => 1,
            'loan_amount'        => 1_000_000,
            'interest_rate'      => '10',
            'payment_type'       => 'monthly',
            'number_of_payments' => 3,
            'given_date'         => '2026-11-13',
            'office_charge'      => 50_000,
            'field_officer_id'   => 7,
            'field_officer_name' => 'Joel Ssemakula',
            'given_by'           => 'Branch cashier',
        ];
    }

    public function currentRev(): int
    {
        $row = $this->db->queryOne('SELECT current_rev FROM sync_revision WHERE id = 1');

        return $row === null ? 0 : (int) $row['current_rev'];
    }

    public function destroy(): void
    {
        $this->database->destroy();
    }
}
