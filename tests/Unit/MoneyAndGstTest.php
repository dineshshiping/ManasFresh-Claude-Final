<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Unit;

use ManasFresh\Core\Money;
use ManasFresh\Services\GstCalculator;
use PHPUnit\Framework\TestCase;

final class MoneyAndGstTest extends TestCase
{
    public function testPaiseRoundTrip(): void
    {
        self::assertSame(12345, Money::toPaise('123.45'));
        self::assertSame(12340, Money::toPaise('123.4'));
        self::assertSame(12300, Money::toPaise('123'));
        self::assertSame('123.45', Money::fromPaise(12345));
        self::assertSame('0.05', Money::fromPaise(5));
        self::assertSame('-1.50', Money::fromPaise(-150));
        self::assertSame('10.00', Money::normalize('10'));
    }

    public function testRejectsInvalidAmounts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::toPaise('12.345');
    }

    public function testHalfUpDivision(): void
    {
        self::assertSame(3, Money::divRound(5, 2));   // 2.5 → 3
        self::assertSame(2, Money::divRound(9, 4));   // 2.25 → 2
        self::assertSame(-3, Money::divRound(-5, 2)); // away from zero
    }

    public function testIndianFormatting(): void
    {
        self::assertSame('₹1,23,45,678.90', Money::format('12345678.90'));
        self::assertSame('₹999.00', Money::format('999'));
        self::assertSame('₹1,000.00', Money::format(100000));
    }

    /** gross = 449×2 = 898.00; taxable = ROUND(898×100/105, 2) = 855.24; tax = 42.76 */
    public function testGstInclusiveLine(): void
    {
        $l = GstCalculator::line(44900, 2, 500);
        self::assertSame(['gross' => 89800, 'taxable' => 85524, 'tax' => 4276], $l);
        $l = GstCalculator::line(129900, 1, 1200); // 1299 / 1.12 = 1159.821… → 1159.82
        self::assertSame(['gross' => 129900, 'taxable' => 115982, 'tax' => 13918], $l);
        $l = GstCalculator::line(33333, 3, 1800); // 999.99 / 1.18 = 847.449… → 847.45
        self::assertSame(['gross' => 99999, 'taxable' => 84745, 'tax' => 15254], $l);
        self::assertSame(['gross' => 1000, 'taxable' => 1000, 'tax' => 0], GstCalculator::line(1000, 1, 0));
        self::assertSame(['gross' => 1000, 'taxable' => 1000, 'tax' => 0], GstCalculator::line(1000, 1, 1800, false));
    }

    public function testIntraStateSplitAlternatesOddPaisa(): void
    {
        $r = GstCalculator::split([['tax' => 101], ['tax' => 33], ['tax' => 40]], true);
        self::assertSame(['cgst' => 51, 'sgst' => 50, 'igst' => 0], $r['lines'][0]);
        self::assertSame(['cgst' => 16, 'sgst' => 17, 'igst' => 0], $r['lines'][1]);
        self::assertSame(['cgst' => 20, 'sgst' => 20, 'igst' => 0], $r['lines'][2]);
        self::assertSame(87, $r['cgst']);
        self::assertSame(87, $r['sgst']);
        // Total 174 is even → equal halves; and per-line |cgst−sgst| ≤ 1 paisa.
        $odd = GstCalculator::split([['tax' => 101]], true);
        self::assertSame(51, $odd['cgst']);   // ROUND(1.01/2) = 0.51
        self::assertSame(50, $odd['sgst']);
    }

    public function testInterStateIsIgst(): void
    {
        $r = GstCalculator::split([['tax' => 101], ['tax' => 33]], false);
        self::assertSame(0, $r['cgst']);
        self::assertSame(134, $r['igst']);
    }

    public function testStateComparisonAndGstin(): void
    {
        self::assertTrue(GstCalculator::sameState('Maharashtra', ' maharashtra '));
        self::assertTrue(GstCalculator::sameState('Jammu & Kashmir', 'Jammu and Kashmir'));
        self::assertFalse(GstCalculator::sameState('Maharashtra', 'Karnataka'));
        self::assertFalse(GstCalculator::sameState('', ''));
        self::assertTrue(GstCalculator::isValidGstin('27ABCDE1234F1Z5'));
        self::assertFalse(GstCalculator::isValidGstin('27ABCDE1234F1X5'));
    }
}
