<?php

namespace App\Modules\Pricing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Price up to a weight. The slab without one takes everything heavier: its amount, plus 'per_step' for each started step, or for each kg when no step is set. */
class RateSlab extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['weight_to' => 'decimal:3', 'amount' => 'decimal:4', 'step' => 'decimal:3', 'per_step' => 'decimal:4'];
}
