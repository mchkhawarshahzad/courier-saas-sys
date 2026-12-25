<?php

namespace App\Modules\Pricing;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Price of one service up to a weight. The slab without an upper weight takes everything above. */
class BasicRate extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['weight_to' => 'decimal:3', 'amount' => 'decimal:4', 'per_extra_kg' => 'decimal:4'];
}
