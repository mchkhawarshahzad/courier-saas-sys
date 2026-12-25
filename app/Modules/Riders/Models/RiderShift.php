<?php

namespace App\Modules\Riders\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon|null $checked_in_at
 * @property Carbon|null $checked_out_at
 */
class RiderShift extends Model
{
    use BelongsToTenant, HasPublicId;

    /** Minutes after the planned start that still count as on time. */
    public const GRACE = 15;

    public const STATES = [
        'planned' => ['Planned', 'mute'], 'waiting' => ['Not checked in', 'warn'], 'on_duty' => ['On duty', 'good'],
        'present' => ['Present', 'good'], 'late' => ['Came late', 'warn'], 'absent' => ['Absent', 'bad'],
    ];

    protected $guarded = [];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'checked_in_at' => 'datetime', 'checked_out_at' => 'datetime'];

    public function state(): string
    {
        return match (true) {
            $this->checked_in_at !== null && $this->checked_out_at === null && $this->ends_at->copy()->addHours(6)->isFuture() => 'on_duty',
            $this->checked_in_at !== null => $this->checked_in_at->greaterThan($this->starts_at->copy()->addMinutes(self::GRACE)) ? 'late' : 'present',
            $this->starts_at->copy()->addMinutes(self::GRACE)->isFuture() => 'planned',
            $this->ends_at->isPast() => 'absent',
            default => 'waiting',
        };
    }

    /** Minutes worked, up to now when still on duty. */
    public function minutes(): int
    {
        return $this->checked_in_at === null ? 0 : (int) $this->checked_in_at->diffInMinutes($this->checked_out_at ?? now()->min($this->ends_at->copy()->addHours(6)), true);
    }

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }
}
