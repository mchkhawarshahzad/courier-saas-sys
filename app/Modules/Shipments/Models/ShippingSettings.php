<?php

namespace App\Modules\Shipments\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One row per company: number formats and online booking. */
class ShippingSettings extends Model
{
    use BelongsToTenant;

    public const DEFAULTS = [
        'tracking_pattern' => 'TRK{YY}{SEQ:7}{CHECK}', 'awb_pattern' => '{SEQ:10}{CHECK}',
    ];

    protected $guarded = [];

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([], self::DEFAULTS);
    }
}
