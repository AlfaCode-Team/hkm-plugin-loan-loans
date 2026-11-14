<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Persistence;

/**
 * The `loan_installments` table: the PLAN. paid_amount, status and paid_date on
 * these rows belong to the payments ledger. This repository writes a row once,
 * at origination, and afterwards only tombstones it.
 */
final class LoanInstallmentRepository extends SyncedTableRepository
{
    /** Columns this table stores as a BOOLEAN. */
    private const array BOOLEANS = ['penalty_applied'];

    protected function table(): string
    {
        return 'loan_installments';
    }

    /** @return list<array<string, mixed>> */
    public function forLoan(int $loanId): array
    {
        return $this->guard('read instalments', fn(): array => array_map(
            $this->normalise(...),
            $this->db->query(
                'SELECT * FROM loan_installments WHERE loan_id = :loan AND deleted_at IS NULL'
                . ' ORDER BY installment_number ASC',
                ['loan' => $loanId],
            ),
        ));
    }

    /** @param array<string, mixed> $row  including `id` */
    public function insert(array $row, int $rev, string $device, string $now): void
    {
        $this->guard('insert instalment', fn() => $this->insertRow($row, $rev, $device, $now));
    }

    public function tombstoneForLoan(int $loanId, int $rev, string $device, string $now): void
    {
        $this->guard('delete instalments', fn() => $this->tombstoneWhere(
            'loan_id = :loan',
            ['loan' => $loanId],
            $rev,
            $device,
            $now,
        ));
    }

    /**
     * Coerce this table's BOOLEAN columns to 1/0 before anything else reads them.
     *
     * The four drivers the kernel supports hand a boolean back four ways.
     * PostgreSQL's BOOLEAN arrives as a PHP bool — or as the string 't' when
     * fetches are stringified, and `(bool) 'f'` is true. Everything above this
     * layer reads one shape.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalise(array $row): array
    {
        foreach (self::BOOLEANS as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = SqlDialect::boolToWire($row[$column]);
            }
        }

        return $row;
    }

}
