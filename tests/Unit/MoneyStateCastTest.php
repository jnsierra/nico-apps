<?php

namespace Tests\Unit;

use App\Filament\Support\MoneyStateCast;
use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyStateCastTest extends TestCase
{
    public function test_the_field_shows_amounts_the_way_they_are_written_here(): void
    {
        $cast = new MoneyStateCast;

        $this->assertSame('1.087.556,25', $cast->set('1087556.25'));
        $this->assertSame('705.000', $cast->set('705000.00'));
        $this->assertSame('705.000', $cast->set(705000));
        $this->assertSame('110.000,50', $cast->set(110000.5));
        $this->assertSame('0', $cast->set(0));
        $this->assertSame('0,05', $cast->set('0.05'));
        // Already as the field writes it: stays as it is.
        $this->assertSame('120.000', $cast->set('120.000'));
        $this->assertSame('1.087.556,25', $cast->set('1.087.556,25'));
        $this->assertNull($cast->set(null));
        $this->assertNull($cast->set(''));
    }

    public function test_the_form_sees_a_plain_decimal(): void
    {
        $cast = new MoneyStateCast;

        $this->assertSame('1087556.25', $cast->get('1.087.556,25'));
        $this->assertSame('120000.00', $cast->get('120.000'));
        $this->assertSame('125000.50', $cast->get('125.000,5'));
        $this->assertSame('705000.00', $cast->get('705000'));
        // Set from code (a test, a default) and not yet through the field.
        $this->assertSame('200000.00', $cast->get(200000));
        $this->assertSame('33333.33', $cast->get(33333.33));
        $this->assertSame('0.00', $cast->get(0));
        $this->assertNull($cast->get(null));
        $this->assertNull($cast->get(''));
    }

    public function test_what_cannot_be_read_is_left_for_validation_to_reject(): void
    {
        $cast = new MoneyStateCast;

        $this->assertSame('mucho', $cast->get('mucho'));
        $this->assertSame('1.2.3', $cast->get('1.2.3'));
        $this->assertSame(-5, $cast->get(-5));
        $this->assertSame('mucho', $cast->set('mucho'));
    }

    public function test_going_to_the_field_and_back_never_changes_an_amount(): void
    {
        $cast = new MoneyStateCast;

        foreach ([0, 1, 5, 99, 100, 12345, 99999999, 108755625, 64096875, 123456789012] as $cents) {
            $this->assertSame(Money::fromCents($cents), $cast->get($cast->set(Money::fromCents($cents))));
            $this->assertSame($cast->set(Money::fromCents($cents)), MoneyStateCast::display($cents));
        }
    }

    public function test_currency_symbols(): void
    {
        $this->assertSame(['$', '€', 'US$', 'GBP'], array_map(Money::symbol(...), ['COP', 'EUR', 'USD', 'GBP']));
    }
}
