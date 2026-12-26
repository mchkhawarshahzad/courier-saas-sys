<?php

namespace App\Modules\Messaging\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A browser that shows messages while the page is closed. */
class PushSubscription extends Model
{
    use BelongsToTenant;

    protected $guarded = [];
}
