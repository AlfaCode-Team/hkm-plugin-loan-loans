<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Persistence;

use Plugins\LoanLoans\Domain\ValueObjects\TimelineEvent;

/**
 * The `loan_timeline` table. Append-only in use: a correction is a new event,
 * never an edit. The only write after insertion is the tombstone that travels
 * with a deleted loan.
 */
final class LoanTimelineRepository extends SyncedTableRepository
{
    protected function table(): string
    {
        return 'loan_timeline';
    }

    /** @return list<array<string, mixed>> */
    public function forLoan(int $loanId): array
    {
        return $this->guard('read loan timeline', fn(): array => $this->db->query(
            'SELECT * FROM loan_timeline WHERE loan_id = :loan AND deleted_at IS NULL'
            . ' ORDER BY event_date ASC, id ASC',
            ['loan' => $loanId],
        ));
    }

    /** @param list<TimelineEvent> $events  appended in order, under one revision */
    public function append(int $loanId, array $events, int $firstId, int $rev, string $device, string $now): void
    {
        $this->guard('append loan timeline', function () use ($loanId, $events, $firstId, $rev, $device, $now): void {
            foreach ($events as $offset => $event) {
                $this->insertRow([
                    'id'            => $firstId + $offset,
                    'loan_id'       => $loanId,
                    'event_type'    => $event->type,
                    'event_date'    => $event->at->format('Y-m-d H:i:s'),
                    'description'   => $event->description,
                    'amount'        => $event->amount,
                    'balance_after' => $event->balanceAfter,
                    'actor_id'      => $event->actorId,
                ], $rev, $device, $now);
            }
        });
    }

    public function tombstoneForLoan(int $loanId, int $rev, string $device, string $now): void
    {
        $this->guard('delete loan timeline', fn() => $this->tombstoneWhere(
            'loan_id = :loan',
            ['loan' => $loanId],
            $rev,
            $device,
            $now,
        ));
    }
}
