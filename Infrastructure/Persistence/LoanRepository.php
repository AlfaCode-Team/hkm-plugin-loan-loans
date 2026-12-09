<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Persistence;

/**
 * The `loans` table.
 *
 * On update, the LEDGER-OWNED columns are never written. paid_so_far,
 * loan_balance, paid_installments, penalty_charged, penalty_paid and
 * next_due_date are maintained by the payments ledger. A loan saved from the
 * web carries whatever those were when it was read; writing them back could
 * overwrite a payment that landed between the read and the write.
 */
final class LoanRepository extends SyncedTableRepository
{
    /** Columns this table stores as a BOOLEAN. */
    private const array BOOLEANS = ['agreement_uploaded', 'needs_review', 'imported'];

    private const array LEDGER_OWNED = [
        'paid_so_far', 'loan_balance', 'paid_installments',
        'penalty_charged', 'penalty_paid', 'next_due_date',
    ];

    /**
     * Columns the ledger may write. Deliberately wider than LEDGER_OWNED: `status`
     * and `days_overdue` are derived from the schedule by the ledger, and
     * `needs_review` is set when the fee terms cannot be trusted. Everything else
     * on a loan row is written by origination or amendment, never by the ledger.
     */
    private const array LEDGER_WRITABLE = [
        'paid_so_far', 'loan_balance', 'paid_installments', 'penalty_charged',
        'penalty_paid', 'next_due_date', 'status', 'days_overdue', 'needs_review',
    ];

    /** Every read excludes tombstones. A deleted loan is absent from listings and lookups alike. */
    private const string LIVE = 'deleted_at IS NULL';

    protected function table(): string
    {
        return 'loans';
    }

    /** @return array<string, mixed>|null  live rows only */
    public function find(int $id): ?array
    {
        return $this->guard('read loan', function () use ($id): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM loans WHERE id = :id AND ' . self::LIVE,
                ['id' => $id],
            );

            return $row === null ? null : $this->normalise($row);
        });
    }

    /** Any row with this number, tombstoned or not: a number is never reissued. */
    public function findByNumber(string $loanNumber): ?array
    {
        return $this->guard('read loan number', fn(): ?array => $this->db->queryOne(
            'SELECT id FROM loans WHERE loan_number = :number',
            ['number' => $loanNumber],
        ));
    }

    /**
     * @param  array{statuses: list<string>, branch_id: ?int, field_officer_id: ?int, customer_id: ?int, overdue: bool, q?: ?string, from?: ?string, to?: ?string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, string $today, int $limit, int $offset): array
    {
        [$where, $params] = $this->criteria($filters, $today);

        return $this->guard('list loans', function () use ($where, $params, $limit, $offset): array {
            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM loans WHERE ' . $where, $params);

            // The paging clause comes from the dialect: SQL Server has no LIMIT,
            // and no driver here accepts a bound one.
            $rows = $this->db->query(
                sprintf(
                    'SELECT * FROM loans WHERE %s ORDER BY given_date DESC, id DESC%s',
                    $where,
                    SqlDialect::of($this->db)->page(max(1, $limit), max(0, $offset)),
                ),
                $params,
            );

            return [
                'rows'  => array_map($this->normalise(...), $rows),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * The loan a customer is still paying: active or late, and live. Only these
     * block a new loan (v1's rule, `openLoanFor`). A paid or closed loan does
     * not, so a customer who has cleared one may borrow again.
     *
     * The most recently given comes first, so the answer is the same on every
     * driver should a customer ever hold two open rows.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenForCustomer(int $customerId): ?array
    {
        return $this->guard('read open loan for customer', function () use ($customerId): ?array {
            $row = $this->db->queryOne(
                "SELECT * FROM loans WHERE customer_id = :customer AND status IN ('active', 'late') AND "
                . self::LIVE
                . ' ORDER BY given_date DESC, id DESC'
                . SqlDialect::of($this->db)->page(1, 0),
                ['customer' => $customerId],
            );

            return $row === null ? null : $this->normalise($row);
        });
    }

    /**
     * @param  array{statuses: list<string>, branch_id: ?int, field_officer_id: ?int, customer_id: ?int, overdue: bool, q?: ?string, from?: ?string, to?: ?string} $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function criteria(array $filters, string $today): array
    {
        $where  = [self::LIVE];
        $params = [];

        if ($filters['statuses'] !== []) {
            $names = [];
            foreach (array_values($filters['statuses']) as $i => $status) {
                $names[]          = ':status' . $i;
                $params['status' . $i] = $status;
            }
            $where[] = 'status IN (' . implode(', ', $names) . ')';
        }
        if ($filters['branch_id'] !== null) {
            $where[]           = 'branch_id = :branch_id';
            $params['branch_id'] = $filters['branch_id'];
        }
        if ($filters['field_officer_id'] !== null) {
            $where[]                    = 'field_officer_id = :field_officer_id';
            $params['field_officer_id'] = $filters['field_officer_id'];
        }
        if ($filters['customer_id'] !== null) {
            $where[]               = 'customer_id = :customer_id';
            $params['customer_id'] = $filters['customer_id'];
        }
        if ($filters['overdue']) {
            // A date comparison, not a money one: an open loan whose next
            // instalment is before today.
            $where[]         = "status IN ('active', 'late') AND next_due_date < :today";
            $params['today'] = $today;
        }

        // Free text: the customer's name or the loan number. Each named
        // placeholder appears once; the same term is bound under two names.
        if (($filters['q'] ?? null) !== null) {
            $like = LikePattern::contains($filters['q']);

            $where[] = "(LOWER(customer_name) LIKE :q_name ESCAPE '" . LikePattern::ESCAPE . "'"
                . " OR LOWER(loan_number) LIKE :q_number ESCAPE '" . LikePattern::ESCAPE . "')";
            $params['q_name']   = $like;
            $params['q_number'] = $like;
        }

        // The given date is a DATE column and both bounds are inclusive.
        if (($filters['from'] ?? null) !== null) {
            $where[]             = 'given_date >= :given_from';
            $params['given_from'] = $filters['from'];
        }
        if (($filters['to'] ?? null) !== null) {
            $where[]           = 'given_date <= :given_to';
            $params['given_to'] = $filters['to'];
        }

        return [implode(' AND ', $where), $params];
    }

    /** @param array<string, mixed> $row  including `id` */
    public function insert(array $row, int $rev, string $device, string $now): void
    {
        $this->guard('insert loan', fn() => $this->insertRow($row, $rev, $device, $now));
    }

    /** @param array<string, mixed> $row  including `id`; ledger-owned columns are dropped */
    public function update(int $id, array $row, int $rev, string $device, string $now): void
    {
        $columns = array_diff_key($row, array_flip(self::LEDGER_OWNED + ['id']));

        $this->guard('update loan', fn() => $this->updateRow($id, $columns, $rev, $device, $now));
    }

    /**
     * The ledger's write path: the columns the payments ledger owns, and nothing
     * else. Only the LoanLedger calls this, inside a transaction that holds the
     * revision lock, so these figures are read and written as one unit.
     *
     * @param array<string, mixed> $columns  a subset of LEDGER_WRITABLE
     */
    public function setLedger(int $id, array $columns, int $rev, string $device, string $now): void
    {
        $unknown = array_diff(array_keys($columns), self::LEDGER_WRITABLE);
        if ($unknown !== []) {
            throw new \LogicException('Not a ledger column: ' . implode(', ', $unknown));
        }

        $this->guard('update loan ledger', fn() => $this->updateRow($id, $columns, $rev, $device, $now));
    }

    public function tombstone(int $id, int $rev, string $device, string $now): void
    {
        $this->guard('delete loan', fn() => $this->tombstoneWhere('id = :id', ['id' => $id], $rev, $device, $now));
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
