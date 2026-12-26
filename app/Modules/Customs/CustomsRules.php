<?php

namespace App\Modules\Customs;

use App\Core\Support\Regions;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Pricing\PriceBook;
use Illuminate\Validation\Rule;

/** The shape of a declaration, the same for every screen and the API. */
class CustomsRules
{
    public const MAX_ITEMS = 50;

    public const FIELDS = ['incoterm', 'reason', 'currency', 'invoice_number', 'invoice_date', 'sender_tax_number', 'receiver_tax_number', 'note', 'items'];

    /** @return array<string, mixed> */
    public static function rules(PriceBook $book, string $at = ''): array
    {
        $rules = [
            'incoterm' => ['required', Rule::in(array_keys(CustomsDeclaration::INCOTERMS))], 'reason' => ['required', Rule::in(array_keys(CustomsDeclaration::REASONS))], 'currency' => ['required', Rule::in($book->currencies())],
            'invoice_number' => ['nullable', 'string', 'max:60'], 'invoice_date' => ['nullable', 'date_format:Y-m-d'], 'sender_tax_number' => ['nullable', 'string', 'max:60'], 'receiver_tax_number' => ['nullable', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:300'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ITEMS], 'items.*' => ['array:description,hs_code,origin,quantity,weight,unit_value'], 'items.*.description' => ['required', 'string', 'min:3', 'max:191'], 'items.*.hs_code' => ['required', 'string', 'regex:/^\d{6,10}\z/'],
            'items.*.origin' => ['required', Rule::in(array_keys(Regions::countries()))], 'items.*.quantity' => ['required', 'integer', 'between:1,1000000'], 'items.*.weight' => ['required', 'decimal:0,3', 'gt:0', 'lt:100000'], 'items.*.unit_value' => ['required', 'decimal:0,4', 'gt:0', 'lt:10000000000'],
        ];

        return array_combine(array_map(fn ($k) => $at.$k, array_keys($rules)), $rules);
    }

    /** @return array<string, string> */
    public static function messages(string $at = ''): array
    {
        return ["{$at}items.required" => __('Add the goods in the parcel.'), "{$at}items.*.hs_code.regex" => __('An HS code has 6 to 10 digits.')];
    }

    /** @return array<string, string> */
    public static function names(string $at = ''): array
    {
        return ["{$at}items.*.description" => __('description'), "{$at}items.*.hs_code" => __('HS code'), "{$at}items.*.origin" => __('country of origin'), "{$at}items.*.quantity" => __('quantity'), "{$at}items.*.weight" => __('weight'), "{$at}items.*.unit_value" => __('value of one')];
    }

    /**
     * People type HS codes as 6109.10.00 and leave rows empty.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<array<string, mixed>>
     */
    public static function tidy(array $items): array
    {
        $items = array_filter($items, fn ($i) => is_array($i) && array_filter(array_diff_key($i, ['origin' => 1]), fn ($v) => $v !== null && $v !== '') !== []);

        return array_values(array_map(fn (array $i) => [...$i, 'hs_code' => is_scalar($i['hs_code'] ?? null) ? str_replace(['.', ' ', '-'], '', (string) $i['hs_code']) : null], $items));
    }
}
