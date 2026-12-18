<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Core\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testParsesCadWithoutFloatRounding(): void
    {
        $m = Money::parse('1234.5', 'cad');
        self::assertSame(123450, $m->minor);
        self::assertSame('CAD', $m->currency);
        self::assertSame('1234.50', $m->toDecimalString());
    }

    public function testXafHasNoDecimals(): void
    {
        self::assertSame(250000, Money::parse('250000', 'XAF')->minor);
        self::assertSame('250000', Money::ofMinor(250000, 'XAF')->toDecimalString());

        $this->expectException(InvalidArgumentException::class);
        Money::parse('10.50', 'XAF');
    }

    public function testRejectsTooManyDecimalsAndGarbage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::parse('1.999', 'USD');
    }

    public function testRejectsNonNumeric(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::parse('12,50', 'CAD');
    }

    public function testRejectsUnsupportedCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::ofMinor(100, 'EUR');
    }

    public function testSmallAndNegativeFormatting(): void
    {
        self::assertSame('0.05', Money::ofMinor(5, 'CAD')->toDecimalString());
        self::assertSame('-12.34', Money::ofMinor(-1234, 'USD')->toDecimalString());
    }

    public function testAddAndSubtractRequireSameCurrency(): void
    {
        $a = Money::ofMinor(1000, 'CAD');
        self::assertSame(1500, $a->add(Money::ofMinor(500, 'CAD'))->minor);
        self::assertSame(500, $a->subtract(Money::ofMinor(500, 'CAD'))->minor);

        $this->expectException(InvalidArgumentException::class);
        $a->add(Money::ofMinor(1, 'USD'));
    }

    public function testPercentageInBasisPoints(): void
    {
        // GST 5% on $1,000.00
        self::assertSame(5000, Money::ofMinor(100000, 'CAD')->percentage(500)->minor);
        // QST 9.975% on $1,000.00 = $99.75
        self::assertSame(9975, Money::ofMinor(100000, 'CAD')->percentage(99750, 10000)->minor);
        // Rounds half away from zero: 13% of $0.50 = 6.5 cents -> 7
        self::assertSame(7, Money::ofMinor(50, 'CAD')->percentage(1300)->minor);
        self::assertSame(-7, Money::ofMinor(-50, 'CAD')->percentage(1300)->minor);
    }
}
