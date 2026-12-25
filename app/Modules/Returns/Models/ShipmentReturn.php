<?php

namespace App\Modules\Returns\Models;

use App\Core\Money\Money;
use App\Core\Support\SeenByViewer;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $decided_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $merchant_answered_at
 */
class ShipmentReturn extends Model
{
    use BelongsToTenant, SeenByViewer;

    protected $table = 'returns';

    protected $guarded = [];

    protected $casts = ['decided_at' => 'datetime', 'completed_at' => 'datetime', 'merchant_answered_at' => 'datetime'];

    public const KINDS = ['origin' => 'Return to sender', 'part' => 'Part of a shipment', 'reverse' => 'Collect from receiver', 'exchange' => 'Exchange'];

    public const REASONS = ['refused' => 'Refused by the receiver', 'wrong_address' => 'Wrong address', 'unavailable' => 'Receiver not reached', 'damaged' => 'Damaged', 'merchant' => 'Asked for by the merchant', 'unwanted' => 'Receiver sends it back', 'wrong_item' => 'Wrong or faulty item', 'other' => 'Other'];

    public const STATES = ['requested' => ['Waiting for a decision', 'warn'], 'authorised' => ['Authorised', 'info'], 'declined' => ['Declined', 'mute'], 'completed' => ['Completed', 'good'], 'cancelled' => ['Cancelled', 'mute']];

    public const ANSWERS = ['confirmed' => ['Confirmed by the merchant', 'good'], 'problem' => ['Merchant reports a problem', 'bad']];

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function reverse(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'reverse_shipment_id');
    }

    /** @return BelongsTo<Shipment, $this> */
    public function exchange(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'exchange_shipment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function signature(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'signature_file_id');
    }

    /** @return BelongsToMany<ShipmentPiece, $this> the pieces it is about, when not all */
    public function pieces(): BelongsToMany
    {
        return $this->belongsToMany(ShipmentPiece::class, 'return_items', 'return_id', 'piece_id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereHas('shipment', fn ($q) => $q->visibleTo($user));
    }

    public function money(): Money
    {
        return Money::of($this->charge, $this->currency);
    }
}
