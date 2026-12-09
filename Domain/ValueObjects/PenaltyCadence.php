<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * How many units of fee an overdue instalment owes.
 *
 *   once   one unit per missed instalment, however late it is
 *   daily  one unit per late day, counted after the grace period
 */
enum PenaltyCadence: string
{
    case Once  = 'once';
    case Daily = 'daily';
}
