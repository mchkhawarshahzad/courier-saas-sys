<?php

namespace App\Modules\Shipments\Models;

use App\Core\Money\Money;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** The price as it was at booking. Never recalculated. */
class ShipmentCharge extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4'];

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}
