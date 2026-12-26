<?php

namespace App\Modules\Finance\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean'];
}
