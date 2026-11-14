<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * One append-only line in a loan's own history. Built by the entity while it
 * changes; the actor is stamped on by the service, which is the only layer that
 * knows who is asking.
 */
final readonly class TimelineEvent
{
    public function __construct(
        public string $type,
        public \DateTimeImmutable $at,
        public string $description,
        public ?int $amount = null,
        public ?int $balanceAfter = null,
        public ?int $actorId = null,
    ) {
    }

    public function by(?int $actorId): self
    {
        return new self($this->type, $this->at, $this->description, $this->amount, $this->balanceAfter, $actorId);
    }
}
