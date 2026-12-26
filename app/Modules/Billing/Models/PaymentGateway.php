<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The account of the platform at a payment gateway.
 *
 * @property array<string, string> $credentials
 * @property Carbon|null $checked_at
 */
class PaymentGateway extends Model
{
    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected $casts = ['credentials' => 'encrypted:array', 'is_active' => 'boolean', 'is_test' => 'boolean', 'checked_at' => 'datetime'];
}
