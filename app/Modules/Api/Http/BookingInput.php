<?php

namespace App\Modules\Api\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Customs\CustomsRules;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Address;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\ServiceType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A booking as programs send it: codes instead of ids, and numbers or text for amounts and weights. */
class BookingInput
{
    private const FIELDS = ['order_ref', 'service', 'payment_method', 'cod_amount', 'declared_value', 'insured', 'promo_code', 'instructions', 'pickup_date', 'pickup_window', 'pieces', 'sender', 'receiver', 'address', 'customs'];

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed> for ShipmentBooker
     */
    public function read(array $given, User $user, BookingCatalogue $catalogue): array
    {
        if ($unknown = array_diff(array_keys($given), self::FIELDS)) {
            // A misspelled "cod_amount" must not become a parcel without cash on delivery.
            throw ValidationException::withMessages(array_fill_keys(array_map(strval(...), $unknown), ['This field is not known.']));
        }

        $input = $this->tidy($given);
        $place = $this->place($input, $user);

        if ($place !== null) {
            $input['sender'] = $place->contact();
            $input['address_id'] = $place->id;
        } elseif (! isset($input['sender'])) {
            $input['sender'] = BookingRules::senderFrom($user->merchant);
        }

        foreach (['sender', 'receiver'] as $party) {
            if (is_array($input[$party] ?? null)) {
                $input[$party]['country'] ??= $catalogue->tenant->country;
            }
        }

        $input['service'] = is_string($input['service'] ?? null) ? $this->service($catalogue, $input['service']) : null;
        $input['payment_method'] ??= in_array($user->merchant->billing_type, ['account', 'prepaid'], true) ? 'account' : 'sender_cash';
        $keep = isset($input['address_id']) ? ['address_id' => $input['address_id']] : [];

        $more = isset($input['customs']) ? ['customs' => ['array:'.implode(',', CustomsRules::FIELDS)], ...CustomsRules::rules($catalogue->prices, 'customs.')] : [];

        if (is_array($input['customs']['items'] ?? null)) {
            $input['customs']['items'] = CustomsRules::tidy($input['customs']['items']);
        }

        return [...Validator::make($input, [...BookingRules::online(), ...$more], [...BookingRules::messages(), ...CustomsRules::messages('customs.')], [...BookingRules::names(), ...CustomsRules::names('customs.')])->validate(), ...$keep];
    }

    public function service(BookingCatalogue $catalogue, string $code): string
    {
        return $catalogue->services->first(fn (ServiceType $s) => strcasecmp($s->code, $code) === 0)->ulid
            ?? throw ValidationException::withMessages(['service' => ['Unknown service. Ask /services for the codes.']]);
    }

    /** @param  array<string, mixed>  $input */
    private function place(array $input, User $user): ?Address
    {
        $places = Address::query()->ownedBy($user)->places();

        return match (true) {
            isset($input['address']) => is_string($input['address']) && ($found = $places->where('ulid', $input['address'])->first()) ? $found : throw new DomainRuleViolation('This address is not in your list. Ask /addresses for them.'),
            isset($input['sender']) => null,
            default => $places->first(),
        };
    }

    /**
     * Numbers become text, as the booking rules expect, and empty text becomes nothing.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function tidy(array $values): array
    {
        return array_map(fn (mixed $v) => match (true) {
            is_array($v) => $this->tidy($v),
            is_int($v), is_float($v) => (string) $v,
            is_string($v) => trim($v) === '' ? null : trim($v),
            default => $v,
        }, $values);
    }
}
