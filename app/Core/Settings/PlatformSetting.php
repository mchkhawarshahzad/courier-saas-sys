<?php

namespace App\Core\Settings;

use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    protected $guarded = [];

    protected $casts = ['value' => 'json'];
}
