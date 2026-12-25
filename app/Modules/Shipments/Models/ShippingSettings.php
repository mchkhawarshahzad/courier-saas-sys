<?php

namespace App\Modules\Shipments\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One row per company: number formats and the percentages added to freight. */
class ShippingSettings extends Model
{
    use BelongsToTenant;

    public const DEFAULTS = [
        'tracking_pattern' => 'TRK{YY}{SEQ:7}{CHECK}', 'awb_pattern' => '{SEQ:10}{CHECK}', 'weight_step' => '0.500', 'fuel_percent' => '0',
        'insurance_percent' => '0', 'cod_fee_percent' => '0', 'cod_fee_minimum' => '0', 'tax_name' => 'Tax', 'tax_percent' => '0',
    ];

    protected $guarded = [];

    protected $casts = [
        'weight_step' => 'decimal:3', 'fuel_percent' => 'decimal:4', 'insurance_percent' => 'decimal:4', 'cod_fee_percent' => 'decimal:4',
        'cod_fee_minimum' => 'decimal:4', 'tax_percent' => 'decimal:4',
    ];

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([], self::DEFAULTS);
    }
}
