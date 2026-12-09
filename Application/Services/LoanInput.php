<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\LoanLoans\Domain\ValueObjects\LoanStatus;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyCadence;
use Plugins\LoanLoans\Domain\ValueObjects\PenaltyType;

/**
 * Turns the raw request into the types the domain takes.
 *
 * It refuses what cannot be a money or a date figure, rather than coercing it:
 * a float is refused as an amount ("1000.5" is not a whole shilling count), and a
 * date must be a real Y-m-d. The domain then checks what the terms MEAN; this
 * class checks what they ARE.
 */
final class LoanInput
{
    /** Fields that become typed columns. Everything else is passed to the domain as a detail. */
    private const array TYPED = [
        'customer_id', 'customer_name', 'branch_id', 'loan_number', 'loan_amount',
        'interest_rate', 'total_to_be_paid', 'payment_type', 'number_of_payments',
        'given_date', 'office_charge',
        'penalty_type', 'late_payment_penalty', 'penalty_cadence', 'penalty_grace_days', 'penalty_cap',
    ];

    /**
     * @param  array<string, mixed> $in
     * @return array{customer_id: int, customer_name: string, branch_id: ?int, loan_number: ?string,
     *               loan_amount: int, interest_rate: string, total_to_be_paid: ?int, payment_type: PaymentType,
     *               number_of_payments: int, given_date: \DateTimeImmutable, office_charge: int,
     *               details: array<string, mixed>}
     */
    public static function create(array $in): array
    {
        $rate = $in['interest_rate'] ?? '0';

        return [
            'customer_id'        => self::int($in, 'customer_id'),
            'customer_name'      => self::string($in, 'customer_name'),
            'branch_id'          => self::optionalInt($in, 'branch_id'),
            'loan_number'        => self::optionalString($in, 'loan_number'),
            'loan_amount'        => self::int($in, 'loan_amount'),
            'interest_rate'      => is_string($rate) || is_int($rate) ? (string) $rate : throw self::bad('interest_rate', 'a percentage'),
            'total_to_be_paid'   => self::optionalInt($in, 'total_to_be_paid'),
            'payment_type'       => self::paymentType($in),
            'number_of_payments' => self::int($in, 'number_of_payments'),
            'given_date'         => self::date($in, 'given_date'),
            'office_charge'      => self::optionalInt($in, 'office_charge') ?? 0,
            'details'            => array_diff_key($in, array_flip(self::TYPED)) + ['penalty' => self::penalty($in)],
        ];
    }

    /**
     * The late-fee terms as a whole-number record. `late_payment_penalty` is the RATE
     * for a percentage and the AMOUNT for a fixed fee, and is never pre-multiplied.
     * Absent terms mean no fee. The domain checks the ranges; this checks the shape.
     *
     * @param  array<string, mixed> $in
     * @return array{type: string, value: int, cadence: string, grace_days: int, cap: ?int}
     */
    private static function penalty(array $in): array
    {
        $type    = (string) ($in['penalty_type'] ?? PenaltyType::Fixed->value);
        $cadence = (string) ($in['penalty_cadence'] ?? PenaltyCadence::Once->value);

        if (PenaltyType::tryFrom($type) === null) {
            throw self::bad('penalty_type', 'one of fixed, percentage');
        }
        if (PenaltyCadence::tryFrom($cadence) === null) {
            throw self::bad('penalty_cadence', 'one of once, daily');
        }

        return [
            'type'       => $type,
            'value'      => self::optionalInt($in, 'late_payment_penalty') ?? 0,
            'cadence'    => $cadence,
            'grace_days' => self::optionalInt($in, 'penalty_grace_days') ?? 0,
            'cap'        => self::optionalInt($in, 'penalty_cap'),
        ];
    }

    /**
     * @param  array<string, mixed> $in
     * @return array{statuses: list<string>, branch_id: ?int, field_officer_id: ?int, customer_id: ?int,
     *               overdue: bool, q: ?string, from: ?string, to: ?string, period: ?string, page: int, per_page: int}
     */
    public static function filters(array $in): array
    {
        $statuses = [];
        if (isset($in['status']) && $in['status'] !== '') {
            foreach (array_map('trim', explode(',', (string) $in['status'])) as $name) {
                if (LoanStatus::tryFrom($name) === null) {
                    throw self::bad('status', 'one of active, late, paid, closed');
                }
                $statuses[] = $name;
            }
        }

        // A malformed range is refused, never dropped: a loan list filtered to a
        // range that silently disappeared shows the wrong loans with no sign of it.
        $from = self::optionalDate($in, 'from');
        $to   = self::optionalDate($in, 'to');

        if ($from !== null && $to !== null && $from > $to) {
            throw self::bad('to', 'on or after from');
        }

        // Free text is trimmed and capped; the repository escapes it for LIKE.
        // `search` is v1's name for the same term. A non-blank `q` wins; `search`
        // is read only when `q` is absent or blank.
        $q = self::freeText($in['q'] ?? null) ?? self::freeText($in['search'] ?? null);

        return [
            'statuses'         => array_values(array_unique($statuses)),
            'branch_id'        => self::optionalInt($in, 'branch_id'),
            'field_officer_id' => self::optionalInt($in, 'field_officer_id'),
            'customer_id'      => self::optionalInt($in, 'customer_id'),
            'overdue'          => filter_var($in['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'q'                => $q,
            'from'             => $from?->format('Y-m-d'),
            'to'               => $to?->format('Y-m-d'),
            'period'           => self::period($in),
            'page'             => max(1, self::optionalInt($in, 'page') ?? 1),
            'per_page'         => min(100, max(1, self::optionalInt($in, 'per_page') ?? 25)),
        ];
    }

    /**
     * v1's named windows. `today`, `week` and `month` are read on the business
     * day, and `all` is no window at all. A from/to range always wins over the
     * period, as it does in v1.
     *
     * @return array{0: ?string, 1: ?string} inclusive [from, to]; null is open
     */
    public static function window(?string $from, ?string $to, ?string $period, string $today): array
    {
        if ($from !== null || $to !== null || $period === null) {
            return [$from, $to];
        }

        $day = new \DateTimeImmutable($today);

        return match ($period) {
            'today' => [$today, $today],
            // v1 has no upper bound on "this week" ("on or after Monday").
            'week'  => [$day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d'), null],
            'month' => [$day->format('Y-m-01'), $day->format('Y-m-t')],
            default => [null, null],
        };
    }

    /** @param array<string, mixed> $in */
    private static function period(array $in): ?string
    {
        if (!isset($in['period']) || $in['period'] === '') {
            return null;
        }

        $period = is_string($in['period']) ? $in['period'] : '';

        if (!in_array($period, ['today', 'week', 'month', 'all'], true)) {
            throw self::bad('period', 'one of today, week, month, all');
        }

        return $period;
    }

    private static function freeText(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $text = trim($value);

        return $text === '' ? null : mb_substr($text, 0, 120);
    }

    /** @param array<string, mixed> $in */
    public static function int(array $in, string $key): int
    {
        return self::optionalInt($in, $key) ?? throw self::bad($key, 'required');
    }

    /** @param array<string, mixed> $in */
    public static function optionalInt(array $in, string $key): ?int
    {
        if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') {
            return null;
        }

        $value = $in[$key];

        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw self::bad($key, 'a whole number');
    }

    /** @param array<string, mixed> $in */
    public static function string(array $in, string $key): string
    {
        $value = self::optionalString($in, $key);

        return $value ?? throw self::bad($key, 'required');
    }

    /** @param array<string, mixed> $in */
    public static function optionalString(array $in, string $key): ?string
    {
        if (!isset($in[$key])) {
            return null;
        }
        if (!is_string($in[$key])) {
            throw self::bad($key, 'text');
        }

        $text = trim($in[$key]);

        return $text === '' ? null : $text;
    }

    /** @param array<string, mixed> $in */
    private static function optionalDate(array $in, string $key): ?\DateTimeImmutable
    {
        if (!isset($in[$key]) || $in[$key] === '') {
            return null;
        }

        return self::date($in, $key);
    }

    /** @param array<string, mixed> $in */
    private static function date(array $in, string $key): \DateTimeImmutable
    {
        $text = self::string($in, $key);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw self::bad($key, 'a date as YYYY-MM-DD');
        }

        return $date;
    }

    /** @param array<string, mixed> $in */
    private static function paymentType(array $in): PaymentType
    {
        $type = PaymentType::tryFrom(self::string($in, 'payment_type'));

        return $type ?? throw self::bad('payment_type', 'one of daily, weekly, monthly');
    }

    private static function bad(string $field, string $expected): ServiceException
    {
        return new ServiceException(
            sprintf('%s must be %s.', $field, $expected),
            layer: 'service.loans',
            context: ['field' => $field],
        );
    }
}
