<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Domain\ValueObjects;

/**
 * The agreed terms of a loan, validated once at the point they are made.
 *
 * All money is integer UGX. `interestRate` is a PERCENT kept as a decimal
 * string ("12.5") so that no float ever touches a money figure; the interest
 * arithmetic below is done in integer thousandths of a percent.
 */
final readonly class LoanTerms
{
    private const int MAX_PAYMENTS = 1000;

    public function __construct(
        public int $loanAmount,
        public int $totalToBePaid,
        public string $interestRate,
        public PaymentType $paymentType,
        public int $numberOfPayments,
        public \DateTimeImmutable $givenDate,
        public int $officeCharge = 0,
    ) {
        if ($loanAmount <= 0) {
            throw new \DomainException('The loan amount must be a positive whole number of UGX.');
        }
        if ($totalToBePaid < $loanAmount) {
            throw new \DomainException('The total to be paid cannot be less than the loan amount.');
        }
        if ($numberOfPayments < 1 || $numberOfPayments > self::MAX_PAYMENTS) {
            throw new \DomainException(sprintf('A loan has between 1 and %d payments.', self::MAX_PAYMENTS));
        }
        if ($officeCharge < 0 || $officeCharge > $loanAmount) {
            throw new \DomainException('The office charge must be between 0 and the loan amount.');
        }

        self::rateInThousandths($interestRate); // validates the format and range
    }

    /**
     * Build terms, deriving the total from principal and interest when the
     * caller did not supply one. The derived total is the only arithmetic here
     * that touches money, and it is exact integer arithmetic.
     */
    public static function of(
        int $loanAmount,
        string $interestRate,
        PaymentType $paymentType,
        int $numberOfPayments,
        \DateTimeImmutable $givenDate,
        int $officeCharge = 0,
        ?int $totalToBePaid = null,
    ): self {
        $total = $totalToBePaid ?? $loanAmount + self::interestOn($loanAmount, $interestRate);

        return new self($loanAmount, $total, $interestRate, $paymentType, $numberOfPayments, $givenDate, $officeCharge);
    }

    /** The interest on a principal, rounded half up to the shilling. */
    public static function interestOn(int $principal, string $rate): int
    {
        // principal × (thousandths / 1000) / 100  ==  principal × thousandths / 100 000
        return intdiv($principal * self::rateInThousandths($rate) + 50_000, 100_000);
    }

    /** "12.5" -> 12500. Rejects anything that is not a plain non-negative decimal. */
    public static function rateInThousandths(string $rate): int
    {
        if (preg_match('/^\d{1,3}(\.\d{1,3})?$/', $rate) !== 1) {
            throw new \DomainException('The interest rate must be a percentage such as 12 or 12.5.');
        }

        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
        $thousandths = ((int) $whole) * 1000 + (int) str_pad($fraction, 3, '0');

        if ($thousandths > 100_000) {
            throw new \DomainException('The interest rate cannot exceed 100%.');
        }

        return $thousandths;
    }

    public function amountGiven(): int
    {
        return $this->loanAmount - $this->officeCharge;
    }
}
