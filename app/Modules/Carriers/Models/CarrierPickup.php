<?php

namespace App\Modules\Carriers\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\Models\Branch;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $wanted_on */
class CarrierPickup extends Model
{
    use BelongsToTenant, HasPublicId;

    public const STATES = ['asking' => ['No answer', 'bad'], 'asked' => ['Ordered', 'good'], 'refused' => ['Refused', 'warn']];

    protected $guarded = [];

    protected $casts = ['wanted_on' => 'date'];

    /** @return BelongsTo<CarrierAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
