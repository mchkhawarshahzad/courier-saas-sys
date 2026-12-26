<?php

namespace App\Modules\Riders\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Nobody is followed during a break.
 *
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 */
class RiderBreak extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
}
