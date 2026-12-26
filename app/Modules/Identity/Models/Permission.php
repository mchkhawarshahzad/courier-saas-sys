<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;

/** Platform-wide list, synced from PermissionCatalogue. */
class Permission extends Model
{
    protected $guarded = [];
}
