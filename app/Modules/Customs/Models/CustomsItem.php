<?php

namespace App\Modules\Customs\Models;

use App\Core\Money\Money;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CustomsItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'weight' => 'decimal:3', 'unit_value' => 'decimal:4'];

    public function value(string $currency): Money
    {
        return Money::of($this->unit_value, $currency)->times($this->quantity);
    }
}
