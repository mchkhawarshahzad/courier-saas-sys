<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property int|null $value */
class TenantFeatureOverride extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['value' => 'integer', 'expires_at' => 'datetime'];
}
