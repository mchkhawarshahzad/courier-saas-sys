<?php

namespace App\Modules\Billing\Models;

use App\Core\Money\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * A price of an add-on. New buyers pay it; those who bought before keep what they agreed.
 */
class AddonPrice extends Model
{
    public const TYPES = ['one_time' => 'Once', 'monthly' => 'Per month', 'annual' => 'Per year', 'usage' => 'Per use'];

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4'];

    public function money(): Money
    {
        return Money::of($this->amount, $this->currency);
    }
}
