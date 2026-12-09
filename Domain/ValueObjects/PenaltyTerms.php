<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * A loan's late-fee agreement, read from the row it is stored on.
 *
 * TWO SOURCES, ONE SHAPE
 *
 *  - Version 2 rows (written by this code) carry typed columns, and every
 *    value is validated here before it is stored: a percentage is 0..100, an
 *    amount and a cap are whole UGX, and a cap of zero or less is refused.
 *
 *  - Version 1 rows predate the typed columns. Their `late_payment_penalty` may
 *    already hold a pre-multiplied AMOUNT where the config says PERCENTAGE (see
 *    the migration that introduced version 2 for the 250x case), so a version-1
 *    percentage is UNTRUSTED: `trusted` is false and no fee accrues on it. A
 *    version-1 fixed fee is trusted, read as the amount it was written as. A
 *    cap that is not a plain whole number is also untrusted, because guessing
 *    it at "uncapped" is what let the cap vanish in v1.
 *
 * An untrusted term never produces a fee. It is refused rather than estimated,
 * and the accrual flags the loan for a person to look at.
 */
final readonly class PenaltyTerms
{
    /**
     * @param ?string $untrustedBecause  why `trusted` is false, for a person reading the flag
     */
    private function __construct(
        public bool $trusted,
        public ?string $untrustedBecause,
        public ?PenaltyType $type,
        public int $value,
        public PenaltyCadence $cadence,
        public int $graceDays,
        public ?int $cap,
    ) {
    }

    /**
     * A version-2 term, validated. Throws \DomainException on anything that is not a
     * whole number in its range.
     */
    public static function v2(PenaltyType $type, int $value, PenaltyCadence $cadence, int $graceDays, ?int $cap): self
    {
        if ($value < 0) {
            throw new \DomainException('A late payment penalty cannot be negative.');
        }
        if ($type === PenaltyType::Percentage && $value > 100) {
            throw new \DomainException('A late payment penalty percentage cannot exceed 100.');
        }
        if ($graceDays < 0) {
            throw new \DomainException('The late payment grace period cannot be negative.');
        }
        if ($cap !== null && $cap < 1) {
            throw new \DomainException('A late payment cap must be a positive whole number of UGX, or left empty for no cap.');
        }

        return new self(true, null, $type, $value, $cadence, $graceDays, $cap);
    }

    /** No late fee at all. The default for a loan given without one. */
    public static function none(): self
    {
        return new self(true, null, PenaltyType::Fixed, 0, PenaltyCadence::Once, 0, null);
    }

    /**
     * The terms a loan row carries, whichever version wrote it.
     *
     * @param array<string, mixed> $row  a `loans` row, or the subset of one that carries penalty columns
     */
    public static function fromRow(array $row): self
    {
        $version = (int) ($row['penalty_terms_version'] ?? 1);

        if ($version >= 2) {
            return self::v2(
                PenaltyType::from((string) ($row['penalty_type'] ?? PenaltyType::Fixed->value)),
                (int) ($row['late_payment_penalty'] ?? 0),
                PenaltyCadence::from((string) ($row['penalty_cadence'] ?? PenaltyCadence::Once->value)),
                (int) ($row['penalty_grace_days'] ?? 0),
                isset($row['penalty_cap']) && $row['penalty_cap'] !== '' ? (int) $row['penalty_cap'] : null,
            );
        }

        return self::legacy($row);
    }

    /** @param array<string, mixed> $row */
    private static function legacy(array $row): self
    {
        $config = self::configOf($row['late_penalty_config'] ?? null);
        $value  = (int) ($row['late_payment_penalty'] ?? 0);

        // The v1 wizard's own default: a fixed fee, charged once, with no grace and no cap.
        $typeName = (string) ($config['type'] ?? 'fixed');
        $apply    = (string) ($config['apply'] ?? 'once');
        $cadence  = $apply === 'daily' ? PenaltyCadence::Daily : PenaltyCadence::Once;
        $grace    = self::wholeOrNull($config['gracePeriod'] ?? 0);
        $graceDays = $grace === null || $grace < 0 ? 0 : $grace;

        $why = null;
        if ($value > 0 && $typeName !== 'fixed') {
            $why = $typeName === 'percentage'
                ? 'written before v2: the stored number may be a pre-multiplied amount, not a rate'
                : 'unknown fee type "' . $typeName . '"';
        } elseif ($value > 0 && !in_array($apply, ['once', 'daily'], true)) {
            $why = 'unknown cadence "' . $apply . '"';
        } elseif ($value > 0 && $grace === null) {
            $why = 'grace period is not a whole number';
        }

        $cap = null;
        if (array_key_exists('cap', $config) && $config['cap'] !== null && $config['cap'] !== '') {
            $parsed = self::wholeOrNull($config['cap']);
            if ($parsed === null || $parsed < 1) {
                $why ??= 'cap "' . (string) $config['cap'] . '" is not a whole number of UGX';
            } else {
                $cap = $parsed;
            }
        }

        return new self(
            trusted: $why === null,
            untrustedBecause: $why,
            type: $typeName === 'percentage' ? PenaltyType::Percentage : PenaltyType::Fixed,
            value: $value,
            cadence: $cadence,
            graceDays: $graceDays,
            cap: $cap,
        );
    }

    /**
     * The fee for ONE unit on an instalment of $instalmentAmount.
     *
     * Integer arithmetic only. A percentage is multiplied first and divided once,
     * with intdiv, which rounds TOWARD ZERO. Every operand here is non-negative, so
     * that is rounding DOWN: at most one shilling per unit in the borrower's favour,
     * and never a fraction of a shilling charged.
     */
    public function perUnit(int $instalmentAmount): int
    {
        if ($this->type === PenaltyType::Percentage) {
            return intdiv($instalmentAmount * $this->value, 100);
        }

        return $this->value;
    }

    /** Stored columns for a version-2 row. */
    public function toColumns(): array
    {
        return [
            'penalty_terms_version' => 2,
            'penalty_type'          => ($this->type ?? PenaltyType::Fixed)->value,
            'penalty_cadence'       => $this->cadence->value,
            'penalty_grace_days'    => $this->graceDays,
            'penalty_cap'           => $this->cap,
        ];
    }

    /**
     * The v1-shaped config, written beside the typed columns so a handset still on
     * the v1 app computes the same figure: for a percentage the stored number is now
     * a RATE, which is exactly what the v1 accrual formula expects.
     *
     * @return array<string, mixed>
     */
    public function compatConfig(): array
    {
        return [
            'type'        => ($this->type ?? PenaltyType::Fixed)->value,
            'apply'       => $this->cadence->value,
            'gracePeriod' => $this->graceDays,
            'cap'         => $this->cap === null ? null : (string) $this->cap,
        ];
    }

    /** @return array<string, mixed> */
    private static function configOf(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /** A whole number from an int or a plain digit string, else null. Never a float. */
    private static function wholeOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
