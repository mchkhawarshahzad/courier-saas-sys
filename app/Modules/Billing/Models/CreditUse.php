<?php

namespace App\Modules\Billing\Models;

use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * What happened to the shipment credits of a company.
 *
 * @property Carbon $created_at
 */
class CreditUse extends Model
{
    use BelongsToTenant;

    protected $table = 'shipment_credit_entries';

    public const UPDATED_AT = null;

    public const TYPES = ['purchase' => 'Added', 'use' => 'Used', 'expire' => 'Expired', 'adjust' => 'Corrected'];

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer', 'balance_after' => 'integer'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('This record is never changed.'));
        static::deleting(fn () => throw new LogicException('This record is never deleted.'));
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
