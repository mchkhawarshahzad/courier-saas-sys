<?php

namespace App\Modules\Shipments;

use App\Core\Support\Regions;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Validation\Rule;

/** The shape of a booking, the same for the panel, the counter and an import. */
class BookingRules
{
    public const MAX_PIECES = 200;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $amount = ['nullable', 'string', 'regex:/^\d{1,13}(\.\d{1,4})?\z/'];
        $weight = 'regex:/^(?!0+(\.0+)?\z)\d{1,5}(\.\d{1,3})?\z/';
        $size = ['nullable', 'string', 'regex:/^(?!0+(\.0+)?\z)\d{1,4}(\.\d{1,2})?\z/'];
        $rules = [
            'merchant' => ['nullable', 'string', 'size:26', 'required_if:payment_method,account'],
            'order_ref' => ['nullable', 'string', 'max:80'],
            'service' => ['required', 'string', 'size:26'],
            'category' => ['nullable', 'string', 'size:26'],
            'origin_branch' => ['required', 'string', 'size:26'],
            'destination_branch' => ['nullable', 'string', 'size:26'],
            'payment_method' => ['required', Rule::in(array_keys(Shipment::PAYMENT))],
            'cod_amount' => $amount, 'declared_value' => $amount, 'discount' => $amount, 'freight' => $amount,
            'currency' => ['nullable', 'string', 'size:3'], 'promo_code' => ['nullable', 'string', 'max:30'],
            'insured' => ['nullable', 'boolean'],
            'instructions' => ['nullable', 'string', 'max:500'],
            'pickup_date' => ['nullable', 'date_format:Y-m-d'],
            'pickup_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)],
            'pieces' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_PIECES],
            'pieces.*.weight' => ['required', 'string', $weight],
            'pieces.*.length' => [...$size, 'required_with:pieces.*.width,pieces.*.height'],
            'pieces.*.width' => [...$size, 'required_with:pieces.*.length,pieces.*.height'],
            'pieces.*.height' => [...$size, 'required_with:pieces.*.length,pieces.*.width'],
            'pieces.*.contents' => ['nullable', 'string', 'max:191'],
        ];

        foreach (['sender', 'receiver'] as $party) {
            $rules += array_combine(array_map(fn ($k) => "{$party}.{$k}", array_keys(self::contact())), self::contact());
        }

        return $rules;
    }

    /** @return array<string, mixed> what merchants, customers and visitors may send */
    public static function online(): array
    {
        return array_diff_key(self::rules(), array_flip(['merchant', 'origin_branch', 'destination_branch', 'discount', 'freight', 'currency']));
    }

    /** @return array<string, mixed> */
    public static function contact(): array
    {
        $countries = Regions::countries();

        return [
            'name' => ['required', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40', 'regex:/^[+0-9][0-9 ()\/.-]{4,}\z/'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'line1' => ['required', 'string', 'max:191'],
            'line2' => ['nullable', 'string', 'max:191'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['required', 'string',
                // Rule::in would parse all 249 names again for every row of an import.
                fn (string $attribute, mixed $value, callable $fail) => is_string($value) && isset($countries[$value]) ? null : $fail(__('The selected :attribute is invalid.')),
            ],
        ];
    }

    /** @return array<string, string> */
    public static function names(): array
    {
        $names = ['cod_amount' => 'cash on delivery', 'order_ref' => 'order reference'];

        foreach (['sender', 'receiver'] as $party) {
            foreach (['name', 'company', 'phone', 'email', 'city', 'state', 'country'] as $key) {
                $names["{$party}.{$key}"] = "{$party} {$key}";
            }
            $names += ["{$party}.line1" => "{$party} address", "{$party}.line2" => "{$party} address line 2", "{$party}.postal_code" => "{$party} postcode"];
        }

        foreach (['weight', 'length', 'width', 'height', 'contents'] as $key) {
            $names["pieces.*.{$key}"] = $key;
        }

        return array_map(__(...), $names);
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'regex' => __('The :attribute is not valid.'),
            'merchant.required_if' => __('Choose the merchant whose account is charged.'),
            'pieces.*.length.required_with' => __('Give length, width and height, or none.'),
            'pieces.*.width.required_with' => __('Give length, width and height, or none.'),
            'pieces.*.height.required_with' => __('Give length, width and height, or none.'),
        ];
    }

    /** @return array<string, mixed> sender details taken from a merchant's record */
    public static function senderFrom(Merchant $merchant): array
    {
        return [
            'name' => $merchant->contact_name, 'company' => $merchant->business_name, 'phone' => $merchant->phone, 'email' => $merchant->email,
            'line1' => $merchant->line1, 'line2' => $merchant->line2, 'city' => $merchant->city, 'state' => $merchant->state,
            'postal_code' => $merchant->postal_code, 'country' => $merchant->country,
        ];
    }
}
