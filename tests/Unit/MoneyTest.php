<?php

namespace Tests\Unit;

use App\Core\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_arithmetic_is_exact(): void
    {
        $sum = Money::zero('USD');

        for ($i = 0; $i < 1000; $i++) {
            $sum = $sum->plus(Money::of('0.1', 'USD'));
        }

        $this->assertSame('100.0000', $sum->amount());
        $this->assertSame('99999999999999.9999', Money::of('99999999999999.9998', 'USD')->plus(Money::of('0.0001', 'USD'))->amount());
    }

    public function test_floats_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of(0.1, 'USD');
    }

    public function test_currencies_never_mix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::of('1', 'USD')->plus(Money::of('1', 'EUR'));
    }

    #[DataProvider('formats')]
    public function test_format_uses_each_currencys_decimals(string $amount, string $currency, string $expected): void
    {
        $this->assertSame($expected, Money::of($amount, $currency)->format());
    }

    public static function formats(): array
    {
        return [
            ['1234567.5', 'USD', 'USD 1,234,567.50'],
            ['1234.5', 'JPY', 'JPY 1,235'],
            ['12.3456', 'KWD', 'KWD 12.346'],
            ['-1500', 'EUR', 'EUR -1,500.00'],
            ['0', 'USD', 'USD 0.00'],
        ];
    }

    public function test_division_rounds_half_up_at_four_decimals(): void
    {
        $this->assertSame('124.1667', Money::of('1490', 'USD')->dividedBy(12)->amount());
    }

    public function test_decimals_follow_iso_4217_on_every_server(): void
    {
        // Some ICU versions say 0 for PKR and several others, which would round charges to whole units.
        foreach (['PKR' => 2, 'LKR' => 2, 'IDR' => 2, 'AED' => 2, 'USD' => 2, 'JPY' => 0, 'UGX' => 0, 'KWD' => 3, 'BHD' => 3, 'OMR' => 3] as $currency => $digits) {
            $this->assertSame($digits, Money::minorDigits($currency), $currency);
        }

        $this->assertSame('PKR 85.48', Money::of('85.48', 'PKR')->format());
    }
}
