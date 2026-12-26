<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A plan or an add-on that a coupon is for.
 */
class CouponItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
