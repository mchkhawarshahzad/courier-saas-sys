<?php

namespace App\Modules\Operations\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property Carbon|null $finished_at
 * @property Carbon|null $checked_at
 * @property array<string, mixed>|null $contents
 */
class Backup extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $casts = ['contents' => 'array', 'is_encrypted' => 'boolean', 'finished_at' => 'datetime', 'checked_at' => 'datetime'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /** Null when everything is as it should be. */
    public static function trouble(): ?string
    {
        $last = self::query()->where('state', 'done')->latest('finished_at')->first();
        $hours = (int) config('backup.max_age_hours');

        return match (true) {
            // A platform of today has had no night yet.
            $last === null => DB::table('tenants')->where('created_at', '<', now()->subHours($hours))->exists() ? 'There is no backup yet.' : null,
            $last->finished_at?->lt(now()->subHours($hours)) => "The last good backup is from {$last->finished_at->format('j M Y, H:i')} UTC.",
            default => null,
        };
    }
}
