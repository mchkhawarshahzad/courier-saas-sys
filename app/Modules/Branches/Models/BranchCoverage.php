<?php

namespace App\Modules\Branches\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class BranchCoverage extends Model
{
    use BelongsToTenant;

    protected $table = 'branch_coverage';

    protected $guarded = [];

    protected $casts = ['pickup' => 'boolean', 'delivery' => 'boolean'];
}
