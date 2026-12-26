<?php

namespace App\Modules\Shops\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One call to a shop or from it. Never with credentials or the content.
 *
 * @property Carbon $created_at
 */
class IntegrationLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['is_ok' => 'boolean'];
}
