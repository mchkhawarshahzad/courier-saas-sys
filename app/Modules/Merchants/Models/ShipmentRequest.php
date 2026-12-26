<?php

namespace App\Modules\Merchants\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Something a merchant asks for. Staff decide.
 *
 * @property Carbon|null $wanted_date
 * @property Carbon|null $decided_at
 */
class ShipmentRequest extends Model
{
    use BelongsToTenant, HasPublicId;

    /** kind => [label, permission staff need to decide] */
    public const KINDS = ['pickup' => ['Pickup', 'shipments.deliver'], 'cancellation' => ['Cancellation', 'shipments.cancel'], 'return' => ['Return', 'shipments.exceptions']];

    /** status => [label, tone] */
    public const STATES = ['open' => ['Waiting for an answer', 'warn'], 'accepted' => ['Accepted', 'good'], 'done' => ['Done', 'mute'], 'declined' => ['Declined', 'bad'], 'withdrawn' => ['Withdrawn', 'mute']];

    protected $guarded = [];

    protected $attributes = ['status' => 'open'];

    protected $casts = ['wanted_date' => 'date', 'decided_at' => 'datetime'];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Address, $this> */
    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    /** @return BelongsToMany<Shipment, $this> */
    public function shipments(): BelongsToMany
    {
        return $this->belongsToMany(Shipment::class, 'shipment_request_items')->orderBy('shipments.id');
    }

    /** @param  Builder<self>  $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type === UserType::Merchant) {
            $query->where('shipment_requests.merchant_id', $user->merchant_id ?? 0);

            return;
        }

        // Without shipments attached, the merchant's home branch decides.
        $ids = app(BranchAccess::class)->ids($user);
        $query->when($ids !== null, fn ($q) => $q->where(fn ($q) => $q
            ->whereHas('shipments', fn ($q) => $q->visibleTo($user))
            ->orWhere(fn ($q) => $q->doesntHave('shipments')->whereHas('merchant', fn ($q) => $q->visibleTo($user)))));
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $user = Auth::guard('web')->user();
        $query = parent::resolveRouteBindingQuery($query, $value, $field);

        if ($user instanceof User) {
            $this->scopeVisibleTo($query, $user);

            return $query;
        }

        return $query->whereRaw('0 = 1');
    }
}
