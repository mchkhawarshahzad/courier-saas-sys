<?php

namespace App\Modules\Pricing\Models;

use App\Core\Support\HasPublicId;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** What one unit of a currency is worth in the base currency from a day on. A new rate is a new row. */
class ExchangeRate extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $casts = ['rate' => 'decimal:10', 'effective_on' => 'date'];
}
