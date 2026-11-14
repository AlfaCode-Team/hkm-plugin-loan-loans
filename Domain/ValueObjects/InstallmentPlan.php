<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/** One line of the plan: what is due, and when. Payments are never part of the plan. */
final readonly class InstallmentPlan
{
    public function __construct(
        public int $number,
        public \DateTimeImmutable $dueDate,
        public int $amount,
    ) {
        if ($number < 1) {
            throw new \DomainException('Instalments are numbered from 1.');
        }
        if ($amount < 0) {
            throw new \DomainException('An instalment cannot be negative.');
        }
    }
}
