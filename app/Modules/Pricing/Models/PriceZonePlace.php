<?php

namespace App\Modules\Pricing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PriceZonePlace extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];
}
