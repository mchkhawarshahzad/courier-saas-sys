<?php

namespace App\Modules\Website\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, mixed> $content */
class WebsiteSection extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['content' => 'array', 'is_visible' => 'boolean'];
}
