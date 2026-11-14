<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\LoanLoans\Domain\ValueObjects\LoanStatus;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;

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
            'details'            => array_diff_key($in, array_flip(self::TYPED)),
        ];
    }

    /**
     * @param  array<string, mixed> $in
     * @return array{statuses: list<string>, branch_id: ?int, field_officer_id: ?int, customer_id: ?int,
     *               overdue: bool, page: int, per_page: int}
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

        return [
            'statuses'         => array_values(array_unique($statuses)),
            'branch_id'        => self::optionalInt($in, 'branch_id'),
            'field_officer_id' => self::optionalInt($in, 'field_officer_id'),
            'customer_id'      => self::optionalInt($in, 'customer_id'),
            'overdue'          => filter_var($in['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'page'             => max(1, self::optionalInt($in, 'page') ?? 1),
            'per_page'         => min(100, max(1, self::optionalInt($in, 'per_page') ?? 25)),
        ];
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
