<?php

namespace App\Modules\Messaging\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How a company sends: its own mail server, its SMS and WhatsApp accounts.
 *
 * @property array<string, string|null> $settings
 * @property Carbon|null $tested_at
 */
class MessageChannel extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['settings'];

    protected $casts = ['settings' => 'encrypted:array', 'is_active' => 'boolean', 'tested_at' => 'datetime'];
}
