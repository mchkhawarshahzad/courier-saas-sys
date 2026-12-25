<?php

namespace App\Modules\Hub\Models;

use App\Modules\Branches\Models\Branch;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $planned_at
 * @property Carbon|null $arrived_at
 * @property Carbon|null $departed_at
 */
class TripStop extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['planned_at' => 'datetime', 'arrived_at' => 'datetime', 'departed_at' => 'datetime'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
