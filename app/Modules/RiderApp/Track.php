<?php

namespace App\Modules\RiderApp;

use App\Modules\RiderApp\Models\RiderLocation;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\RiderBreak;
use App\Modules\Riders\Models\RiderShift;
use App\Modules\Riders\RiderManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/** Where riders were while they worked. A point outside of a shift, or in a break, is thrown away here too. */
class Track
{
    public const KEEP_DAYS = 30;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  list<array{at: string, latitude: float|string, longitude: float|string, accuracy?: float|string|null}>  $points
     * @return int how many lay within working time
     */
    public function add(Rider $rider, Carbon $clock, array $points): int
    {
        $skew = (int) $clock->diffInSeconds(now(), false);
        $shifts = RiderShift::query()->where('rider_id', $rider->id)->whereNotNull('checked_in_at')->where('checked_in_at', '>', now()->subDays(self::KEEP_DAYS))->get();
        $breaks = RiderBreak::query()->whereIn('rider_shift_id', $shifts->modelKeys())->get();
        $rows = [];
        $last = null;

        foreach ($points as $point) {
            $at = Carbon::parse($point['at'])->utc()->addSeconds($skew)->startOfSecond();
            $shift = $at->isFuture() ? null : $shifts->first(fn (RiderShift $s) => $at->greaterThanOrEqualTo($s->checked_in_at->startOfSecond()) && $at->lessThanOrEqualTo($s->checked_out_at ?? $s->ends_at->copy()->addHours(6)));

            if ($shift === null || $breaks->contains(fn (RiderBreak $b) => $at->greaterThan($b->started_at) && ($b->ended_at === null || $at->lessThan($b->ended_at)))) {
                continue;
            }

            $rows[] = ['tenant_id' => $this->context->idOrFail(), 'rider_id' => $rider->id, 'rider_shift_id' => $shift->id, 'latitude' => $point['latitude'], 'longitude' => $point['longitude'], 'accuracy' => isset($point['accuracy']) ? min(65535, (int) $point['accuracy']) : null, 'recorded_at' => $at];

            if ($last === null || $at->greaterThan($last[1])) {
                $last = [[(string) $point['latitude'], (string) $point['longitude']], $at];
            }
        }

        RiderLocation::query()->insertOrIgnore($rows);

        if ($last !== null) {
            RiderManager::seen($rider, ...$last);
        }

        return count($rows);
    }
}
