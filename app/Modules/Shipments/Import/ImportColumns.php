<?php

namespace App\Modules\Shipments\Import;

use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\Shipment;

/** The columns of an import file, and how one row becomes the same input as the booking form. */
class ImportColumns
{
    /** column => [required, what to write] */
    public const COLUMNS = [
        'order_ref' => [false, 'Your own order number'],
        'receiver_name' => [true, 'Full name'], 'receiver_company' => [false, ''], 'receiver_phone' => [true, 'With country code'], 'receiver_email' => [false, ''],
        'receiver_address' => [true, 'Street and number'], 'receiver_address_2' => [false, ''], 'receiver_city' => [true, ''], 'receiver_state' => [false, ''],
        'receiver_postcode' => [false, ''], 'receiver_country' => [false, 'Two letters, such as AE. Empty means your own country'],
        'service' => [true, 'Service code'], 'category' => [false, 'Parcel category name'],
        'weight_kg' => [false, 'Weight of each piece. Required unless piece_list is used'], 'length_cm' => [false, ''], 'width_cm' => [false, ''], 'height_cm' => [false, ''],
        'pieces' => [false, 'Number of equal pieces. Empty means 1'], 'piece_list' => [false, 'For unequal pieces: 2.5x30x20x10; 1.2 (kg x length x width x height)'],
        'contents' => [false, ''], 'declared_value' => [false, 'Amount only'], 'insured' => [false, 'yes or no'], 'cod_amount' => [false, 'Cash to collect'],
        'payment_method' => [false, 'sender_cash, receiver_pays or account'], 'discount' => [false, ''], 'freight' => [false, 'Overrides your rates'],
        'instructions' => [false, ''], 'pickup_date' => [false, 'YYYY-MM-DD'], 'destination_branch' => [false, 'Branch code. Empty uses branch coverage'],
        'sender_name' => [false, 'Sender columns are required when no merchant is chosen'], 'sender_company' => [false, ''], 'sender_phone' => [false, ''], 'sender_email' => [false, ''],
        'sender_address' => [false, ''], 'sender_address_2' => [false, ''], 'sender_city' => [false, ''], 'sender_state' => [false, ''], 'sender_postcode' => [false, ''], 'sender_country' => [false, ''],
    ];

    /** Only staff may use these. */
    public const STAFF = ['discount', 'freight', 'destination_branch'];

    private const CONTACT = ['name' => 'name', 'company' => 'company', 'phone' => 'phone', 'email' => 'email', 'line1' => 'address', 'line2' => 'address_2', 'city' => 'city', 'state' => 'state', 'postal_code' => 'postcode', 'country' => 'country'];

    /** "Receiver Name*" and "receiver-name" both mean receiver_name. */
    public static function header(string $cell): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim($cell))), '_');
    }

    /**
     * @param  list<string>  $headers
     * @return list<string> required columns that are missing
     */
    public static function missing(array $headers, bool $hasMerchant): array
    {
        $needed = array_keys(array_filter(self::COLUMNS, fn ($c) => $c[0]));

        if (! $hasMerchant) {
            array_push($needed, 'sender_name', 'sender_phone', 'sender_address', 'sender_city');
        }

        $missing = array_values(array_diff($needed, $headers));

        return array_intersect(['weight_kg', 'piece_list'], $headers) === [] ? [...$missing, 'weight_kg'] : $missing;
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    public static function toInput(array $row, Import $import, ?Merchant $merchant, BookingCatalogue $catalogue): array
    {
        $get = fn (string $key) => ($row[$key] ?? '') === '' ? null : trim($row[$key]);
        $party = function (string $party) use ($get, $catalogue) {
            $contact = array_map(fn ($column) => $get("{$party}_{$column}"), self::CONTACT);
            $contact['country'] = strtoupper($contact['country'] ?? $catalogue->tenant->country);

            return $contact;
        };
        $sender = $party('sender');
        $service = mb_strtolower((string) $get('service'));
        $category = mb_strtolower((string) $get('category'));
        $branch = mb_strtolower((string) $get('destination_branch'));

        return [
            'merchant' => $merchant?->ulid,
            'order_ref' => $get('order_ref'),
            // A merchant's own details fill in when the file has no sender.
            'sender' => $merchant && $sender['name'] === null ? ($import->address?->contact() ?? BookingRules::senderFrom($merchant)) : $sender,
            'address_id' => $sender['name'] === null ? $import->address_id : null,
            'receiver' => $party('receiver'),
            'service' => $catalogue->services->first(fn ($s) => mb_strtolower($s->code) === $service || mb_strtolower($s->name) === $service)->ulid ?? ($service === '' ? null : 'unknown'),
            'category' => $category === '' ? null : ($catalogue->categories->first(fn ($c) => mb_strtolower($c->name) === $category)->ulid ?? 'unknown'),
            'origin_branch' => $import->origin->ulid,
            'destination_branch' => $branch === '' ? null : ($catalogue->branches->first(fn ($b) => mb_strtolower($b->code) === $branch)->ulid ?? 'unknown'),
            'payment_method' => $get('payment_method') !== null ? str_replace(' ', '_', mb_strtolower($get('payment_method'))) : ($merchant?->billing_type === 'account' ? 'account' : array_key_first(Shipment::PAYMENT)),
            'cod_amount' => $get('cod_amount'), 'declared_value' => $get('declared_value'), 'discount' => $get('discount'), 'freight' => $get('freight'),
            'insured' => $get('insured') === null ? false : match (mb_strtolower($get('insured'))) {
                'yes', 'y', '1', 'true' => true, 'no', 'n', '0', 'false' => false, default => $get('insured'),
            },
            'instructions' => $get('instructions'), 'pickup_date' => $get('pickup_date'), 'pickup_window' => null,
            'pieces' => self::pieces($get),
        ];
    }

    /** @return list<array<string, ?string>> */
    private static function pieces(callable $get): array
    {
        if ($get('piece_list') !== null) {
            return array_values(array_map(function (string $piece) use ($get) {
                $parts = array_map(trim(...), preg_split('/\s*[x×*]\s*/iu', trim($piece)) ?: []);

                // An odd number of parts is kept as text, so validation reports it.
                return in_array(count($parts), [1, 4], true)
                    ? ['weight' => $parts[0], 'length' => $parts[1] ?? null, 'width' => $parts[2] ?? null, 'height' => $parts[3] ?? null, 'contents' => $get('contents')]
                    : ['weight' => $piece, 'length' => null, 'width' => null, 'height' => null, 'contents' => null];
            }, array_filter(explode(';', $get('piece_list')), fn ($p) => trim($p) !== '')));
        }

        $count = $get('pieces') ?? '1';

        if (! preg_match('/^\d{1,3}\z/', $count) || (int) $count > BookingRules::MAX_PIECES) {
            return [];
        }

        return array_fill(0, (int) $count, ['weight' => $get('weight_kg'), 'length' => $get('length_cm'), 'width' => $get('width_cm'), 'height' => $get('height_cm'), 'contents' => $get('contents')]);
    }
}
