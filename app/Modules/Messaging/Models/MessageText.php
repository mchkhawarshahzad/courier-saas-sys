<?php

namespace App\Modules\Messaging\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A company's own words in place of the standard text. */
class MessageText extends Model
{
    use BelongsToTenant;

    protected $guarded = [];
}
