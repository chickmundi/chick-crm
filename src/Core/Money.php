<?php

declare(strict_types=1);

namespace ChickCRM\Core;

use InvalidArgumentException;

/**
 * An amount in integer minor units plus an ISO 4217 currency code.
 * Never uses floats for arithmetic.
 */
final class Money
{
    /** Decimal places per supported currency. XAF has no minor unit. */
    public const DECIMALS = [
        'CAD' => 2,
        'USD' => 2,
        'XAF' => 0,
    ];

    private function __construct(
        public readonly int $minor,
        public readonly string $currency
    ) {
    }

    public static function ofMinor(int $minor, string $currency): self
    {
        return new self($minor, self::checkCurrency($currency));
    }

    /**
     * Parses a decimal string such as "1234.50" without float rounding.
     */
    public static function parse(string $amount, string $currency): self
    {
        $currency = self::checkCurrency($currency);
        $decimals = self::DECIMALS[$currency];
        $amount = trim($amount);

        if (preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', $amount, $m) !== 1) {
            throw new InvalidArgumentException('Amount must be a plain decimal number.');
        }
        $fraction = $m[3] ?? '';
        if (strlen($fraction) > $decimals) {
            throw new InvalidArgumentException(
                sprintf('%s allows at most %d decimal places.', $currency, $decimals)
            );
        }
        $minor = (int) ($m[2] . str_pad($fraction, $decimals, '0'));

        return new self($m[1] === '-' ? -$minor : $minor, $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    /**
     * Applies a rate in basis points (1 bp = 0.01%), rounding half away from zero.
     * Example: QST 9.975% = 997.5 bp is passed as 99750 with $scale = 10000.
     */
    public function percentage(int $rate, int $scale = 100): self
    {
        $numerator = $this->minor * $rate;
        $denominator = 100 * $scale;
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        if (abs($remainder) * 2 >= $denominator) {
            $quotient += $numerator >= 0 ? 1 : -1;
        }

        return new self($quotient, $this->currency);
    }

    public function toDecimalString(): string
    {
        $decimals = self::DECIMALS[$this->currency];
        $abs = (string) abs($this->minor);
        if ($decimals === 0) {
            return ($this->minor < 0 ? '-' : '') . $abs;
        }
        $abs = str_pad($abs, $decimals + 1, '0', STR_PAD_LEFT);

        return ($this->minor < 0 ? '-' : '')
            . substr($abs, 0, -$decimals) . '.' . substr($abs, -$decimals);
    }

    /** @return array{amount_minor:int, currency:string, amount:string} */
    public function toArray(): array
    {
        return [
            'amount_minor' => $this->minor,
            'currency' => $this->currency,
            'amount' => $this->toDecimalString(),
        ];
    }

    private static function checkCurrency(string $currency): string
    {
        $currency = strtoupper($currency);
        if (!array_key_exists($currency, self::DECIMALS)) {
            throw new InvalidArgumentException('Unsupported currency: ' . $currency);
        }

        return $currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($other->currency !== $this->currency) {
            throw new InvalidArgumentException('Cannot combine amounts in different currencies.');
        }
    }
}
