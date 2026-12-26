<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One try to charge a saved card. Written before the gateway is asked.
 *
 * @property Carbon $created_at
 */
class PaymentAttempt extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4'];
}
