<?php

namespace App\Modules\Shipments\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, string> $query */
class SavedFilter extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['query' => 'array'];
}
