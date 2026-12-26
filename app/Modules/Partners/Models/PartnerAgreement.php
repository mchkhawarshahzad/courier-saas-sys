<?php

namespace App\Modules\Partners\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 */
class PartnerAgreement extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date'];

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /** @return HasMany<CommissionRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(CommissionRule::class, 'agreement_id')->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeOn(Builder $query, string $day): void
    {
        $query->whereDate('starts_on', '<=', $day)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day));
    }

    public function state(string $today): string
    {
        return match (true) {
            $this->starts_on->toDateString() > $today => 'later',
            $this->ends_on !== null && $this->ends_on->toDateString() < $today => 'ended',
            default => 'running',
        };
    }
}
