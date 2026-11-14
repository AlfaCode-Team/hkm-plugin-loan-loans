<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * How often an instalment falls due. The schema allows exactly these three
 * (`loans.payment_type`), and nothing else is a schedule.
 */
enum PaymentType: string
{
    case Daily   = 'daily';
    case Weekly  = 'weekly';
    case Monthly = 'monthly';

    /**
     * The due date of instalment $n (1-based), counted from the day the loan was
     * given. Instalment 1 falls one period after the given date, not on it.
     */
    public function dueDate(\DateTimeImmutable $givenDate, int $n): \DateTimeImmutable
    {
        if ($n < 1) {
            throw new \DomainException('Instalments are numbered from 1.');
        }

        return match ($this) {
            self::Daily   => $givenDate->modify('+' . $n . ' days'),
            self::Weekly  => $givenDate->modify('+' . (7 * $n) . ' days'),
            self::Monthly => self::addMonths($givenDate, $n),
        };
    }

    /**
     * Calendar months, clamped to the end of a short month. Adding months to
     * 31 January by PHP's modify() would roll into March; a customer promised
     * "the 31st" is due on the last day of February instead.
     */
    private static function addMonths(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $firstOfTarget = $date->modify('first day of this month')->modify('+' . $months . ' months');
        $day           = min((int) $date->format('j'), (int) $firstOfTarget->format('t'));

        return $firstOfTarget->setDate(
            (int) $firstOfTarget->format('Y'),
            (int) $firstOfTarget->format('n'),
            $day,
        );
    }
}
