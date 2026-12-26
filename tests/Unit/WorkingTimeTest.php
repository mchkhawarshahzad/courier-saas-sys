<?php

namespace Tests\Unit;

use App\Core\Support\WorkingTime;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class WorkingTimeTest extends TestCase
{
    private function week(string $zone = 'Asia/Karachi', array $closed = []): WorkingTime
    {
        return new WorkingTime($zone, ['mon' => ['09:00', '17:00'], 'tue' => ['09:00', '17:00'], 'wed' => ['09:00', '17:00'], 'thu' => ['09:00', '17:00'], 'fri' => ['09:00', '13:00'], 'sat' => null, 'sun' => null], $closed);
    }

    public function test_only_working_minutes_count(): void
    {
        $at = fn (string $local, string $zone = 'Asia/Karachi') => Carbon::parse($local, $zone);
        $utc = fn (string $local) => $at($local)->setTimezone('UTC')->toDateTimeString();
        $w = $this->week();
        // Thursday 16:30, two hours: half an hour left that day, the rest on Friday.
        $this->assertSame($utc('2027-01-08 10:30'), $w->add($at('2027-01-07 16:30'), 120)->toDateTimeString());
        // Friday noon, two hours: one before closing, one on Monday.
        $this->assertSame($utc('2027-01-11 10:00'), $w->add($at('2027-01-08 12:00'), 120)->toDateTimeString());
        // The same with Monday off, and written on a Sunday.
        $this->assertSame($utc('2027-01-12 10:00'), $this->week(closed: ['2027-01-11'])->add($at('2027-01-08 12:00'), 120)->toDateTimeString());
        $this->assertSame($utc('2027-01-11 09:30'), $w->add($at('2027-01-10 03:00'), 30)->toDateTimeString());
        // Exactly until closing time.
        $this->assertSame($utc('2027-01-07 17:00'), $w->add($at('2027-01-07 16:30'), 30)->toDateTimeString());
        $this->assertSame(120, $w->between($at('2027-01-08 12:00'), $at('2027-01-11 10:00')));
        $this->assertSame(0, $w->between($at('2027-01-09 12:00'), $at('2027-01-10 10:00')));
        $this->assertSame(0, $w->between($at('2027-01-11 10:00'), $at('2027-01-08 12:00')));
    }

    public function test_without_hours_every_minute_counts_also_when_the_clock_changes(): void
    {
        $w = new WorkingTime('Europe/Warsaw', null, []);
        $from = Carbon::parse('2027-03-27 20:00', 'Europe/Warsaw');
        $this->assertSame($from->copy()->addMinutes(1000)->getTimestamp(), $w->add($from, 1000)->getTimestamp());
        $this->assertSame(1000, $w->between($from, $from->copy()->addMinutes(1000)));
    }

    public function test_a_company_that_never_opens_does_not_hang(): void
    {
        $this->assertTrue((new WorkingTime('UTC', ['mon' => null], []))->add(Carbon::parse('2027-01-01'), 60)->isAfter('2030-01-01'));
    }
}
