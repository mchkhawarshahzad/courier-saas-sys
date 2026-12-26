<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;

/** Not tenant-scoped because it also serves platform admins. Use only through AccountTokens. */
class AccountToken extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];
}
