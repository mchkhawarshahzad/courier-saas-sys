<?php

namespace App\Modules\Merchants\Models;

use App\Core\Support\HasPublicId;
use App\Core\Support\Regions;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** The address book of a merchant or a customer: where parcels start, and who receives them. */
class Address extends Model
{
    use BelongsToTenant, HasPublicId;

    /** Places a shipment can start from. */
    public const PLACES = ['store' => 'Store', 'warehouse' => 'Warehouse', 'pickup' => 'Pickup address'];

    public const RECIPIENT = 'recipient';

    public const CONTACT = ['name', 'company', 'phone', 'email', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'];

    protected $guarded = [];

    protected $attributes = ['is_active' => true, 'is_default' => false];

    protected $casts = ['is_default' => 'boolean', 'is_active' => 'boolean'];

    /** @param  Builder<self>  $query */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        $query->where('is_active', true)->when($user->type === UserType::Merchant,
            fn ($q) => $q->where('merchant_id', $user->merchant_id ?? 0),
            fn ($q) => $q->whereNull('merchant_id')->where('user_id', $user->id));
    }

    /** @param  Builder<self>  $query */
    public function scopePlaces(Builder $query): void
    {
        $query->whereIn('kind', array_keys(self::PLACES))->orderByDesc('is_default')->orderBy('label')->orderBy('id');
    }

    /** Someone else's address does not exist. */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $user = Auth::guard('web')->user();
        $query = parent::resolveRouteBindingQuery($query, $value, $field);

        if ($user instanceof User) {
            $this->scopeOwnedBy($query, $user);

            return $query;
        }

        return $query->whereRaw('0 = 1');
    }

    /** @return array<string, ?string> the shape a booking uses */
    public function contact(): array
    {
        return $this->only(self::CONTACT);
    }

    public function title(): string
    {
        return $this->label ?: ($this->company ?: $this->name);
    }

    public function oneLine(): string
    {
        return implode(', ', array_filter([$this->line1, $this->city, $this->postal_code, Regions::countries()[$this->country] ?? $this->country]));
    }
}
