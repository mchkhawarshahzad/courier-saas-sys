<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;

/** @property int|null $value */
class PlanFeature extends Model
{
    protected $guarded = [];

    protected $casts = ['value' => 'integer'];
}
