<?php

namespace App\Modules\Merchants;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use Illuminate\Support\Facades\DB;

/** Saved addresses of a merchant or a customer. */
class AddressBook
{
    public const MAX = 5000;

    /** @param  array<string, mixed>  $data */
    public function save(User $user, ?Address $address, array $data): Address
    {
        return DB::transaction(function () use ($user, $address, $data) {
            // The owner's rows are changed one at a time, so there is never a second default.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($address === null && Address::query()->ownedBy($user)->count() >= self::MAX) {
                throw new DomainRuleViolation(__('Your address book is full. Remove addresses you no longer use.'));
            }

            $address ??= new Address($user->type === UserType::Merchant ? ['merchant_id' => $user->merchant_id, 'user_id' => null] : ['user_id' => $user->id]);
            $address->fill($data);
            $isPlace = isset(Address::PLACES[$address->kind]);
            $others = Address::query()->ownedBy($user)->whereIn('kind', array_keys(Address::PLACES))->when($address->exists, fn ($q) => $q->whereKeyNot($address->id));
            $address->is_default = $isPlace && ($address->is_default || (clone $others)->where('is_default', true)->doesntExist());

            // Before saving: a new address would otherwise be among the others.
            if ($address->is_default) {
                $others->update(['is_default' => false]);
            }

            $address->save();

            return $address;
        });
    }

    /** Shipments keep pointing to a removed address, so it is only hidden. */
    public function remove(User $user, Address $address): void
    {
        DB::transaction(function () use ($user, $address) {
            $wasDefault = $address->is_default;
            $address->update(['is_active' => false, 'is_default' => false]);

            if ($wasDefault) {
                Address::query()->ownedBy($user)->places()->first()?->update(['is_default' => true]);
            }
        });
    }

    /** @param  array<string, ?string>  $contact */
    public function remember(User $user, array $contact): void
    {
        $same = Address::query()->ownedBy($user)->where('kind', Address::RECIPIENT)->where('phone', $contact['phone'])->where('line1', $contact['line1'])->first();
        $this->save($user, $same, [...$contact, 'kind' => Address::RECIPIENT]);
    }
}
