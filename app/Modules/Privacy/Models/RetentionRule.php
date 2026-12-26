<?php

namespace App\Modules\Privacy\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** For how long this company keeps one kind of record. Without a rule the platform's own time counts. */
class RetentionRule extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['days' => 'integer'];
}
