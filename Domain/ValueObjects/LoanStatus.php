<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * Where a loan stands. The legal moves are fixed here, in one place, so no
 * caller can invent a transition by writing a string to the column.
 *
 *   active -> late    an instalment fell due unpaid (see Loan::markLate)
 *   late   -> active  caught up: the next instalment is no longer overdue
 *   active|late -> paid    the stored balance reached zero
 *   paid   -> closed  the file is archived
 *
 * `closed` is terminal. A paid loan does not go back to active here: a
 * reversed payment is a ledger correction owned by the payments module.
 */
enum LoanStatus: string
{
    case Active = 'active';
    case Late   = 'late';
    case Paid   = 'paid';
    case Closed = 'closed';

    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Active => $to === self::Late || $to === self::Paid,
            self::Late   => $to === self::Active || $to === self::Paid,
            self::Paid   => $to === self::Closed,
            self::Closed => false,
        };
    }

    /** Loans still owed money: the ones the overdue listing is about. */
    public function isOpen(): bool
    {
        return $this === self::Active || $this === self::Late;
    }
}
