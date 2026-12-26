<?php

namespace App\Modules\Website\Models;

use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 */
class WebsiteBanner extends SiteEntry
{
    protected $casts = ['is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    /** @return BelongsTo<StoredFile, $this> */
    public function image(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'image_file_id');
    }

    /** @param  Builder<static>  $query */
    public function scopeShown(Builder $query, string $locale): void
    {
        parent::scopeShown($query, $locale);
        $query->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** @return array{string, string} label and tone */
    public function state(): array
    {
        return match (true) {
            ! $this->is_active => ['Off', 'mute'],
            $this->ends_at?->isPast() => ['Ended', 'mute'],
            $this->starts_at?->isFuture() => ['Scheduled', 'info'],
            default => ['Showing', 'good'],
        };
    }
}
