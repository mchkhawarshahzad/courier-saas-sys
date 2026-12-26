<?php

namespace App\Modules\Support\Models;

use App\Core\Money\Money;
use App\Core\Support\HasPublicId;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Payout;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money asked for because a parcel was lost, damaged or late.
 *
 * @property Carbon|null $decided_at
 * @property Carbon|null $paid_at
 */
class Claim extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    public const KINDS = ['loss' => 'Missing parcel', 'damage' => 'Damaged parcel', 'delay' => 'Late delivery'];

    public const STATES = ['submitted' => ['Waiting for a decision', 'warn'], 'approved' => ['Accepted', 'info'], 'declined' => ['Declined', 'muted'], 'paid' => ['Paid', 'good'], 'withdrawn' => ['Withdrawn', 'muted']];

    protected $casts = ['claimed' => 'decimal:4', 'approved' => 'decimal:4', 'decided_at' => 'datetime', 'paid_at' => 'datetime'];

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Payout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }

    public function money(string $column): Money
    {
        return Money::of($this->getAttribute($column) ?? '0', $this->currency);
    }
}
