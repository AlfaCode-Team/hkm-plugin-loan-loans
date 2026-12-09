<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanLoans;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\LoanLoans\Infrastructure\Persistence\SqlDialect;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/**
 * What SqlDialect COMPILES, for all four drivers the kernel supports.
 *
 * This suite exists because of an asymmetry in how the four get exercised.
 * MySQL, PostgreSQL and SQLite are all reachable from a developer machine, so
 * the rest of this plugin's tests run the real SQL against them. SQL Server is
 * not: it has no native macOS build, `pdo_sqlsrv` is not installed here, and
 * there is no container runtime to host one. Its branch therefore ships
 * written-but-never-executed.
 *
 * Asserting the TEXT is not the same as proving the server accepts it, and
 * nothing here should be read as that claim. What it does catch is the class
 * of defect that would otherwise sit undetected until someone deployed on SQL
 * Server: a swapped argument, a dropped keyword, a lock hint that silently
 * became an empty string. The paging case is the sharp one — `LIMIT` takes the
 * COUNT first and `OFFSET … FETCH` takes the OFFSET first, so a straight copy
 * of the argument order compiles to valid SQL that returns the wrong page.
 */
final class SqlDialectTest extends TestCase
{
    // ───────────────────────────────────────────────────────────── naming ──

    public static function driverAliases(): array
    {
        return [
            'mysql'                 => ['mysql', SqlDialect::MYSQL],
            'mariadb is mysql'      => ['mariadb', SqlDialect::MYSQL],
            'pgsql'                 => ['pgsql', SqlDialect::PGSQL],
            'postgres'              => ['postgres', SqlDialect::PGSQL],
            'postgresql'            => ['postgresql', SqlDialect::PGSQL],
            'sqlite'                => ['sqlite', SqlDialect::SQLITE],
            'sqlite3'               => ['sqlite3', SqlDialect::SQLITE],
            'sqlsrv'                => ['sqlsrv', SqlDialect::SQLSRV],
            'mssql'                 => ['mssql', SqlDialect::SQLSRV],
            'sqlserver'             => ['sqlserver', SqlDialect::SQLSRV],
            // FreeTDS. PDO reports the driver name as 'dblib', and it is the
            // only way to reach SQL Server from a PHP build without
            // pdo_sqlsrv — so it must land on the SQL Server dialect and not
            // on the default.
            'dblib is sql server'   => ['dblib', SqlDialect::SQLSRV],
            'case and padding'      => ['  SqlSrv ', SqlDialect::SQLSRV],
        ];
    }

    #[DataProvider('driverAliases')]
    public function test_every_spelling_a_driver_reports_maps_to_one_dialect(string $raw, string $expected): void
    {
        self::assertSame($expected, SqlDialect::named($raw)->name);
    }

    public function test_an_unknown_driver_throws_rather_than_defaulting(): void
    {
        // Defaulting is what this class exists to prevent: the wrong guess is
        // either a syntax error on SQL Server or a SILENTLY dropped FOR UPDATE
        // on MySQL, and the second one corrupts a counter rather than failing.
        $this->expectException(RepositoryException::class);
        SqlDialect::named('oracle');
    }

    public function test_an_empty_driver_names_how_to_supply_one(): void
    {
        try {
            SqlDialect::named('');
            self::fail('An unnamed driver must not be guessed.');
        } catch (RepositoryException $e) {
            self::assertStringContainsString('DB_DRIVER', $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────── page ──

    public function test_paging_puts_the_offset_first_on_sql_server_and_the_count_first_elsewhere(): void
    {
        // The whole point of the test. Same page, two argument orders.
        self::assertSame(' LIMIT 10 OFFSET 20', SqlDialect::named('mysql')->page(10, 20));
        self::assertSame(' LIMIT 10 OFFSET 20', SqlDialect::named('pgsql')->page(10, 20));
        self::assertSame(' LIMIT 10 OFFSET 20', SqlDialect::named('sqlite')->page(10, 20));
        self::assertSame(
            ' OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY',
            SqlDialect::named('sqlsrv')->page(10, 20),
        );
    }

    public function test_a_first_page_still_emits_an_offset_on_sql_server(): void
    {
        // FETCH NEXT is a syntax error without an OFFSET before it, so the
        // zero case cannot be optimised away.
        self::assertSame(' OFFSET 0 ROWS FETCH NEXT 25 ROWS ONLY', SqlDialect::named('sqlsrv')->page(25));
        self::assertSame(' LIMIT 25 OFFSET 0', SqlDialect::named('mysql')->page(25));
    }

    #[DataProvider('everyDriver')]
    public function test_nonsense_paging_numbers_are_clamped_not_interpolated(string $driver): void
    {
        // These are written into the SQL rather than bound, so a negative or
        // zero value has to be made safe HERE or it becomes malformed SQL.
        $sql = SqlDialect::named($driver)->page(-5, -1);

        self::assertStringNotContainsString('-', $sql);
        self::assertMatchesRegularExpression('/\b1\b/', $sql);
    }

    public static function everyDriver(): array
    {
        return [['mysql'], ['pgsql'], ['sqlite'], ['sqlsrv']];
    }

    // ─────────────────────────────────────────────────────────────── lock ──

    public function test_the_row_lock_is_taken_exactly_once_per_driver(): void
    {
        // Each driver must take its lock on ONE side. Both sides empty is a
        // lost update; both sides populated is a syntax error on SQL Server.
        foreach (['mysql', 'pgsql', 'sqlsrv'] as $driver) {
            $d = SqlDialect::named($driver);
            self::assertNotSame(
                $d->tableLock() === '',
                $d->rowLock() === '',
                "[{$driver}] must lock on exactly one of tableLock()/rowLock().",
            );
        }
    }

    public function test_sql_server_locks_on_the_table_and_holds_to_commit(): void
    {
        $d = SqlDialect::named('sqlsrv');

        // UPDLOCK alone releases at the end of the STATEMENT, so a second
        // writer reads the same counter. HOLDLOCK is what makes it last.
        self::assertSame(' WITH (UPDLOCK, HOLDLOCK)', $d->tableLock());
        self::assertSame('', $d->rowLock());
    }

    public function test_mysql_and_postgres_lock_with_a_trailing_for_update(): void
    {
        foreach (['mysql', 'pgsql'] as $driver) {
            self::assertSame('', SqlDialect::named($driver)->tableLock());
            self::assertSame(' FOR UPDATE', SqlDialect::named($driver)->rowLock());
        }
    }

    public function test_sqlite_emits_no_lock_at_all(): void
    {
        // Not an oversight: SQLite serialises writers for the whole
        // transaction, and `FOR UPDATE` is a syntax error there.
        $d = SqlDialect::named('sqlite');

        self::assertSame('', $d->tableLock());
        self::assertSame('', $d->rowLock());
    }

    // ─────────────────────────────────────────────────────────────── bool ──

    public static function booleans(): array
    {
        return [
            'postgres false string'  => ['f', false],
            'postgres true string'   => ['t', true],
            'mysql tinyint zero'     => ['0', false],
            'mysql tinyint one'      => ['1', true],
            'sql server bit zero'    => [0, false],
            'sql server bit one'     => [1, true],
            'native false'           => [false, false],
            'native true'            => [true, true],
            'null is false'          => [null, false],
            'empty string is false'  => ['', false],
            'word false'             => ['false', false],
            'word FALSE upper'       => ['FALSE', false],
            'word no'                => ['no', false],
            'word off'               => ['off', false],
            'word true'              => ['true', true],
        ];
    }

    #[DataProvider('booleans')]
    public function test_a_fetched_boolean_reads_the_same_from_every_driver(mixed $raw, bool $expected): void
    {
        // (bool) 'f' is TRUE in PHP. PostgreSQL hands back exactly that string
        // whenever the value is stringified, so a plain cast inverts the flag.
        self::assertSame($expected, SqlDialect::bool($raw));
    }

    #[DataProvider('booleans')]
    public function test_the_wire_form_is_always_one_or_zero(mixed $raw, bool $expected): void
    {
        // A pull page is JSON a handset parses. Left to the driver the same
        // row serialises as 1 from MySQL and true from PostgreSQL, making the
        // wire format depend on where the server happens to be deployed.
        $wire = SqlDialect::boolToWire($raw);

        self::assertSame($expected ? 1 : 0, $wire);
        self::assertIsInt($wire);
    }

    // ───────────────────────────────────────────────────────────────── of ──

    public function test_a_port_that_only_has_driver_is_still_recognised(): void
    {
        // The Database plugin's adapter HAS driver() but does not declare
        // DriverAware, so an `instanceof` check alone misses the one adapter
        // this plugin actually runs against.
        $port = new class extends FakeDatabasePort {
            public function driver(): string
            {
                return 'pgsql';
            }
        };

        self::assertFalse($port instanceof DriverAware);
        self::assertSame(SqlDialect::PGSQL, SqlDialect::of($port)->name);
    }

    public function test_a_port_declaring_driveraware_is_recognised(): void
    {
        $port = new class extends FakeDatabasePort implements DriverAware {
            public function driver(): string
            {
                return 'sqlsrv';
            }
        };

        self::assertSame(SqlDialect::SQLSRV, SqlDialect::of($port)->name);
    }

    public function test_a_port_that_cannot_name_its_driver_falls_back_to_the_env(): void
    {
        // The plugin's own PooledDatabaseAdapter offers neither route.
        $previous = $_ENV['DB_DRIVER'] ?? null;
        $_ENV['DB_DRIVER'] = 'mysql';

        try {
            self::assertSame(SqlDialect::MYSQL, SqlDialect::of(new FakeDatabasePort())->name);
        } finally {
            if ($previous === null) {
                unset($_ENV['DB_DRIVER']);
            } else {
                $_ENV['DB_DRIVER'] = $previous;
            }
        }
    }
}

/**
 * A DatabasePort that answers nothing. Only SqlDialect::of() is under test
 * here, and it reads no data — it asks the port what driver it speaks.
 */
class FakeDatabasePort implements DatabasePort
{
    public function query(string $sql, array $params = []): array
    {
        return [];
    }

    public function queryOne(string $sql, array $params = []): ?array
    {
        return null;
    }

    public function execute(string $sql, array $params = []): int
    {
        return 0;
    }

    public function upsert(string $table, array $values, array $conflictColumns, ?array $updateColumns = null): int
    {
        return 0;
    }

    public function lastInsertId(?string $sequence = null): string
    {
        return '0';
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollback(): void
    {
    }

    public function inTransaction(): bool
    {
        return false;
    }
}
