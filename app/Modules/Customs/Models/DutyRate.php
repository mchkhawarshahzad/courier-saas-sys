<?php

namespace App\Modules\Customs\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DutyRate extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['duty_percent' => 'decimal:4', 'tax_percent' => 'decimal:4', 'allowance' => 'decimal:4', 'on_freight' => 'boolean'];
}
