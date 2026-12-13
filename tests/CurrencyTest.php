<?php

declare(strict_types=1);

namespace LiteCartPayPal\Tests;

use LiteCartPayPal\Currency;
use PHPUnit\Framework\TestCase;

final class CurrencyTest extends TestCase
{
    public function testTwoDecimalCurrenciesArePadded(): void
    {
        self::assertSame('19.90', Currency::format(19.9, 'USD'));
        self::assertSame('0.00', Currency::format(0, 'EUR'));
        self::assertSame('1234.50', Currency::format('1234.5', 'GBP'));
    }

    public function testZeroDecimalCurrenciesHaveNoFraction(): void
    {
        self::assertSame('1500', Currency::format(1500, 'JPY'));
        self::assertSame('1500', Currency::format(1500.4, 'JPY'));
        self::assertSame('1501', Currency::format(1500.6, 'HUF'));
    }

    public function testThreeDecimalCurrenciesUseThreePlaces(): void
    {
        self::assertSame('12.340', Currency::format(12.34, 'KWD'));
        self::assertSame('12.340', Currency::format(12.34, 'TND'));
    }

    public function testCurrencyCodeIsCaseInsensitive(): void
    {
        self::assertSame(0, Currency::exponent('jpy'));
        self::assertSame(2, Currency::exponent('usd'));
    }

    public function testAmountsEqualComparesFormattedValues(): void
    {
        self::assertTrue(Currency::amountsEqual('19.99', 19.99, 'USD'));
        self::assertTrue(Currency::amountsEqual(100 / 0.9, '111.11', 'EUR'));
        self::assertFalse(Currency::amountsEqual('19.99', '19.98', 'USD'));
    }
}
