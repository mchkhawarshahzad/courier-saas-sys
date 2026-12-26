<?php

namespace App\Modules\Hub\Models;

use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $occurred_at
 */
class BagEvent extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['occurred_at' => 'datetime'];

    public const KINDS = ['opened' => 'Bag started', 'sealed' => 'Sealed', 'reopened' => 'Opened again', 'dispatched' => 'Left', 'arrived' => 'Arrived', 'broken' => 'Arrived with a broken seal', 'emptied' => 'Emptied', 'removed' => 'Parcel taken out'];

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
