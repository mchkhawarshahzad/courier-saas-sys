<?php

namespace App\Modules\Finance\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon|null $closed_through */
class FinanceSettings extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $table = 'finance_settings';

    protected $casts = ['closed_through' => 'date'];

    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([], ['settle_after' => 'counted', 'payment_days' => 14]);
    }
}
