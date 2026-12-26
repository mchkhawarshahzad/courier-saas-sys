<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use App\Modules\Billing\Enums\BillingInterval;
use Illuminate\Database\Eloquent\Model;

/** @property BillingInterval $billing_interval */
class PlanPrice extends Model
{
    protected $guarded = [];

    protected $casts = ['billing_interval' => BillingInterval::class, 'amount' => 'decimal:4'];

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}
