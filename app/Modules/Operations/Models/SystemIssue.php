<?php

namespace App\Modules\Operations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One fault, however often it happened.
 *
 * @property Carbon $first_at
 * @property Carbon $last_at
 */
class SystemIssue extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['first_at' => 'datetime', 'last_at' => 'datetime', 'told_at' => 'datetime', 'solved_at' => 'datetime'];
}
