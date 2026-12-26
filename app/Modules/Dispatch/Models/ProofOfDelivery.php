<?php

namespace App\Modules\Dispatch\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $code_verified_at
 * @property Carbon $delivered_at
 * @property Carbon|null $voided_at
 */
class ProofOfDelivery extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $table = 'proofs_of_delivery';

    protected $guarded = [];

    protected $casts = ['code_verified_at' => 'datetime', 'delivered_at' => 'datetime', 'voided_at' => 'datetime'];

    public const RELATIONS = ['self' => 'The receiver', 'family' => 'Family', 'colleague' => 'Colleague', 'neighbour' => 'Neighbour', 'guard' => 'Reception or guard', 'other' => 'Other'];

    /** @return BelongsTo<DeliveryAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(DeliveryAttempt::class, 'attempt_id');
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function signature(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'signature_file_id');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'photo_file_id');
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column), $this->currency);
    }
}
