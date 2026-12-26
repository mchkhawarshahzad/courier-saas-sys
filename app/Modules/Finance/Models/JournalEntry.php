<?php

namespace App\Modules\Finance\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property Carbon $entry_date
 * @property Carbon $created_at
 */
class JournalEntry extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['entry_date' => 'date', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A posted entry cannot be changed. Reverse it.'));
        static::deleting(fn () => throw new LogicException('A posted entry cannot be deleted. Reverse it.'));
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<self, $this> */
    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /** @return HasOne<self, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }
}
