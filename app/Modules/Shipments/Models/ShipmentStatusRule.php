<?php

namespace App\Modules\Shipments\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ShipmentStatusRule extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['same_branch_only' => 'boolean'];
}
