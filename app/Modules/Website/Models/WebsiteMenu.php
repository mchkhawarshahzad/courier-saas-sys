<?php

namespace App\Modules\Website\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property list<array{label: string, link: ?string, children: list<array{label: string, link: string}>}> $items */
class WebsiteMenu extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['items' => 'array'];
}
