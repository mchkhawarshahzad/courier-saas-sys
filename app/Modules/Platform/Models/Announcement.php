<?php

namespace App\Modules\Platform\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 */
class Announcement extends Model
{
    use HasUlids;

    public const LEVELS = ['info' => 'Information', 'warn' => 'Warning', 'bad' => 'Critical'];

    protected $guarded = [];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<PlatformAdmin, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'created_by');
    }

    /** @param Builder<self> $query */
    public function scopeLive(Builder $query): void
    {
        $query->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** @param Builder<self> $query */
    public function scopeUnseenBy(Builder $query, User $user): void
    {
        $query->whereNotExists(fn ($q) => $q->from('announcement_dismissals')
            ->whereColumn('announcement_id', 'announcements.id')->where('user_id', $user->id));
    }

    public function state(): string
    {
        return match (true) {
            $this->starts_at->isFuture() => 'Scheduled',
            $this->ends_at?->isPast() => 'Ended',
            default => 'Live',
        };
    }
}
