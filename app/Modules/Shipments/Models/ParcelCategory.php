<?php

namespace App\Modules\Shipments\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ParcelCategory extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];
}
