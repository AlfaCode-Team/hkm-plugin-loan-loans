<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * The write rules every synced table in this module shares.
 *
 * Every write takes the revision it is given, and stamps the device, and the
 * timestamps. A delete is a tombstone: `deleted_at` is set and the row stays,
 * so the tombstone travels to handsets. Nothing here issues DELETE.
 *
 * Column names come from the calling repository's own code, never from a
 * request. Values are always bound.
 */
abstract class SyncedTableRepository
{
    public function __construct(
        protected readonly DatabasePort $db,
    ) {
    }

    abstract protected function table(): string;

    /** @param array<string, mixed> $columns  including `id` */
    protected function insertRow(array $columns, int $rev, string $device, string $now): void
    {
        $values = $columns + [
            'rev'        => $rev,
            'device_id'  => $device,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];

        $names = array_keys($values);

        $this->db->execute(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $this->table(),
                implode(', ', $names),
                implode(', ', array_map(static fn(string $n): string => ':' . $n, $names)),
            ),
            $values,
        );
    }

    /** @param array<string, mixed> $columns  WITHOUT `id`: the key is never rewritten */
    protected function updateRow(int $id, array $columns, int $rev, string $device, string $now): void
    {
        $values = $columns + [
            'rev'        => $rev,
            'device_id'  => $device,
            'updated_at' => $now,
        ];

        $assignments = implode(', ', array_map(
            static fn(string $c): string => sprintf('%s = :%s', $c, $c),
            array_keys($values),
        ));

        $this->db->execute(
            sprintf('UPDATE %s SET %s WHERE id = :where_id', $this->table(), $assignments),
            $values + ['where_id' => $id],
        );
    }

    /**
     * @param array<string, mixed> $params  bound values for $where, which must not
     *                                      reuse the names rev, device, now or deleted
     */
    protected function tombstoneWhere(string $where, array $params, int $rev, string $device, string $now): int
    {
        return $this->db->execute(
            sprintf(
                'UPDATE %s SET deleted_at = :deleted, rev = :rev, device_id = :device, updated_at = :now'
                . ' WHERE %s AND deleted_at IS NULL',
                $this->table(),
                $where,
            ),
            $params + ['deleted' => $now, 'rev' => $rev, 'device' => $device, 'now' => $now],
        );
    }

    /**
     * Turn a driver failure into the layer's own exception, so no vendor
     * exception escapes the repository.
     *
     * @template T
     * @param  callable(): T $work
     * @return T
     */
    protected function guard(string $what, callable $work): mixed
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Failed to ' . $what . '.',
                layer: 'repository.loans',
                previous: $e,
            );
        }
    }
}
