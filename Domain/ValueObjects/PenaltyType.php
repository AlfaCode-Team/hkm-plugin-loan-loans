<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * What the stored late-fee number MEANS. The enum is the only place the two
 * spellings exist, so a typo cannot fragment the rule into a third one.
 *
 *   fixed       late_payment_penalty is the AMOUNT, whole UGX, charged per unit
 *   percentage  late_payment_penalty is the RATE, a whole percent 0..100, of the instalment
 */
enum PenaltyType: string
{
    case Fixed      = 'fixed';
    case Percentage = 'percentage';
}
