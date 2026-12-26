<?php

namespace App\Modules\Support\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon $day */
class ClosedDay extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['day' => 'date'];
}
