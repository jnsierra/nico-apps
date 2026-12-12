<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    /** Money::format puts a non-breaking space after the symbol. */
    private static function nbsp(string $text): string
    {
        return str_replace(' ', "\u{a0}", $text);
    }

    public function test_decimal_text_becomes_cents_without_floats(): void
    {
        $this->assertSame(224130000, Money::toCents('2241300.00'));
        $this->assertSame(4133750, Money::toCents('41337.5'));
        $this->assertSame(-40525000, Money::toCents('-405250'));
        $this->assertSame(1, Money::toCents('0.005'));
        $this->assertSame(0, Money::toCents('0.004'));
        $this->assertSame(50, Money::toCents('.5'));
        $this->assertSame(1999, Money::toCents(19.99));
        $this->assertSame(0, Money::toCents(null));
    }

    public function test_cents_go_back_to_decimal_text(): void
    {
        $this->assertSame('2241300.00', Money::fromCents(224130000));
        $this->assertSame('-0.05', Money::fromCents(-5));
    }

    public function test_text_that_is_not_a_number_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::toCents('12,50');
    }

    public function test_conversion_rounds_to_the_cent(): void
    {
        // 90 EUR at 4350.123456 COP = 391511.11104 COP
        $this->assertSame(39151111, Money::convert(9000, '4350.123456'));
        $this->assertSame(9000, Money::convert(9000, '1'));
        // 0.01 × 0.5 = 0.005 → rounds up to one cent
        $this->assertSame(1, Money::convert(1, '0.5'));
    }

    public function test_format_shows_cents_only_when_there_are_any(): void
    {
        $this->assertSame(self::nbsp('$ 1.087.556,25'), Money::format(108755625, 'COP'));
        $this->assertSame(self::nbsp('$ 405.250'), Money::format(40525000, 'COP'));
        $this->assertSame(self::nbsp('−$ 640.968,75'), Money::format(-64096875, 'COP'));
        $this->assertSame(self::nbsp('€ 90'), Money::format(9000, 'EUR'));
        $this->assertSame('2,25', Money::formatWeight(225));
        $this->assertSame('2', Money::formatWeight(200));
    }

    public function test_amounts_typed_by_hand_are_read_the_local_way(): void
    {
        $this->assertSame(12000000, Money::parseLocal('120000'));
        $this->assertSame(12000000, Money::parseLocal('120.000'), 'Three digits after a dot are thousands.');
        $this->assertSame(12000050, Money::parseLocal('120.000,50'));
        $this->assertSame(108755625, Money::parseLocal('1.087.556,25'));
        $this->assertSame(108755625, Money::parseLocal(" $\u{a0}1.087.556,25 "));
        $this->assertSame(12050, Money::parseLocal('120,5'));
        $this->assertSame(12050, Money::parseLocal('120.50'));
        $this->assertSame(108755625, Money::parseLocal('1,087,556.25'));
        $this->assertSame(12000000, Money::parseLocal('120,000'));
        $this->assertSame(0, Money::parseLocal('0'));

        foreach (['', 'abc', '-500', '12.34.56', '1.2345', '120.000.5', '1e5', '9999999999999', '12,345,67'] as $text) {
            $this->assertNull(Money::parseLocal($text), "[{$text}] should not be read");
        }
    }
}
