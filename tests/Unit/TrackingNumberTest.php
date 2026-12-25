<?php

namespace Tests\Unit;

use App\Modules\Shipments\TrackingNumbers;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrackingNumberTest extends TestCase
{
    public function test_patterns_are_filled_in(): void
    {
        $at = Carbon::parse('2026-03-09');
        $this->assertSame('KHI-26-03-0000042', TrackingNumbers::format('{BRANCH}-{YY}-{MM}-{SEQ:7}', 42, 'KHI', $at));
        // A counter that outgrows its width gets longer; it never repeats.
        $this->assertSame('A12345', TrackingNumbers::format('A{SEQ:4}', 12345, 'KHI', $at));
        $this->assertSame('79927398713', TrackingNumbers::format('{SEQ:10}{CHECK}', 7992739871, 'KHI', $at)); // the published Luhn example
    }

    public function test_the_check_digit_catches_every_single_digit_error(): void
    {
        $number = 'TRK2600048';
        $digit = TrackingNumbers::checkDigit($number);

        for ($i = 3; $i < 10; $i++) {
            for ($d = 0; $d < 10; $d++) {
                if ((string) $d !== $number[$i]) {
                    $this->assertNotSame($digit, TrackingNumbers::checkDigit(substr_replace($number, (string) $d, $i, 1)));
                }
            }
        }
    }

    #[DataProvider('patterns')]
    public function test_patterns_are_checked(string $pattern, bool $valid): void
    {
        $this->assertSame($valid, TrackingNumbers::isValidPattern($pattern));
    }

    public static function patterns(): array
    {
        return [
            ['TRK{YY}{SEQ:7}{CHECK}', true], ['{SEQ:4}', true], ['{BRANCH}-{SEQ:8}', true],
            ['TRK{YY}', false], ['{SEQ:3}', false], ['{SEQ:13}', false], ['{SEQ:7}{SEQ:7}', false], ['trk{SEQ:7}', false], ['A B{SEQ:7}', false], ['{DAY}{SEQ:7}', false], ['<b>{SEQ:7}', false], ['ABCDEFGHIJKLM{SEQ:7}', false], ["{SEQ:7}\n", false],
        ];
    }
}
