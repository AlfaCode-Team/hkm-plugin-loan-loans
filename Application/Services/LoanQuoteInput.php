<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\LoanLoans\Domain\ValueObjects\PaymentType;

/**
 * The terms a quote needs, parsed with the same rules loan creation applies to
 * the same fields. A quote has no customer, so it does not ask for one.
 */
final class LoanQuoteInput
{
    /**
     * @param  array<string, mixed> $in
     * @return array{loan_amount: int, interest_rate: string, total_to_be_paid: ?int, payment_type: PaymentType,
     *               number_of_payments: int, given_date: \DateTimeImmutable, office_charge: int}
     */
    public static function parse(array $in): array
    {
        $rate = $in['interest_rate'] ?? '0';

        if (!is_string($rate) && !is_int($rate)) {
            throw self::bad('interest_rate', 'a percentage');
        }

        return [
            'loan_amount'        => LoanInput::int($in, 'loan_amount'),
            'interest_rate'      => (string) $rate,
            'total_to_be_paid'   => LoanInput::optionalInt($in, 'total_to_be_paid'),
            'payment_type'       => self::paymentType($in),
            'number_of_payments' => LoanInput::int($in, 'number_of_payments'),
            'given_date'         => self::date($in, 'given_date'),
            'office_charge'      => LoanInput::optionalInt($in, 'office_charge') ?? 0,
        ];
    }

    /** @param array<string, mixed> $in */
    private static function paymentType(array $in): PaymentType
    {
        $type = PaymentType::tryFrom(LoanInput::string($in, 'payment_type'));

        return $type ?? throw self::bad('payment_type', 'one of daily, weekly, monthly');
    }

    /** @param array<string, mixed> $in */
    private static function date(array $in, string $key): \DateTimeImmutable
    {
        $text = LoanInput::string($in, $key);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw self::bad($key, 'a date as YYYY-MM-DD');
        }

        return $date;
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
