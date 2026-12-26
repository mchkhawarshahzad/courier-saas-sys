<?php

namespace App\Modules\Privacy;

use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Takes the people off finished shipments and leaves everything that is counted:
 * numbers, amounts, weights, dates and cities. History that no code may change is
 * changed here only, in the columns that name a person.
 */
class ShipmentPrivacy
{
    public const GONE = '[erased]';

    public function __construct(private readonly TenantContext $context, private readonly TenantStorage $storage) {}

    /** Closed, and nobody needs the people any more: no money on the way, no return and no claim open. */
    public function finished(): Builder
    {
        return $this->withoutBlockers(DB::table('shipments')->where('shipments.tenant_id', $this->context->idOrFail())->whereNull('shipments.erased_at')->whereNotNull('shipments.closed_at'));
    }

    public function withoutBlockers(Builder $query): Builder
    {
        foreach ($this->blockers() as $blocker) {
            $query->whereNotExists($blocker);
        }

        return $query;
    }

    /** @return array<string, \Closure(Builder): mixed> */
    public function blockers(): array
    {
        $on = fn (Builder $q, string $table) => $q->select(DB::raw(1))->from($table)->whereColumn("{$table}.shipment_id", 'shipments.id')->whereColumn("{$table}.tenant_id", 'shipments.tenant_id');

        return [
            'cash' => fn (Builder $q) => $on($q, 'cash_collections')->whereIn('cash_collections.state', ['rider', 'partner', 'handed']),
            'return' => fn (Builder $q) => $on($q, 'returns')->whereNotNull('returns.open_shipment'),
            'claim' => fn (Builder $q) => $on($q, 'claims')->whereIn('claims.state', ['submitted', 'approved']),
        ];
    }

    /**
     * @param  list<int>  $ids  shipments that are finished
     * @param  list<'sender'|'receiver'>  $sides
     */
    public function erase(array $ids, array $sides = ['sender', 'receiver']): void
    {
        $tenant = $this->context->idOrFail();
        $receiver = in_array('receiver', $sides, true);
        $change = ['instructions' => null];

        foreach ($sides as $side) {
            $change += ["{$side}_name" => self::GONE, "{$side}_company" => null, "{$side}_phone" => '', "{$side}_email" => null, "{$side}_line1" => self::GONE, "{$side}_line2" => null, "{$side}_postal_code" => null];
        }

        if ($receiver) {
            $change += ['receiver_latitude' => null, 'receiver_longitude' => null];
        }

        if (count($sides) === 2) {
            $change += ['erased_at' => now()];
        }

        DB::transaction(function () use ($ids, $tenant, $receiver, $change, $sides) {
            $of = fn (string $table) => DB::table($table)->where('tenant_id', $tenant)->whereIn('shipment_id', $ids);
            $files = [];

            DB::table('shipments')->where('tenant_id', $tenant)->whereIn('id', $ids)->update($change);
            $of('messages')->delete();
            $of('import_rows')->update(['payload' => '{}', 'errors' => null]);
            $of('integration_orders')->update(['data' => null]);
            $of('customs_declarations')->update([...array_fill_keys(array_map(fn ($side) => "{$side}_tax_number", $sides), null), 'note' => null]);
            DB::table('audit_logs')->where('tenant_id', $tenant)->where('subject_type', 'Shipment')->whereIn('subject_id', $ids)->update(['old_values' => null, 'new_values' => null]);
            DB::table('happenings')->where('tenant_id', $tenant)->whereIn('subject_id', $ids)->where('kind', 'like', 'shipment.%')->delete();
            // Labels and papers carry the address in print.
            array_push($files, ...$of('carrier_shipments')->whereNotNull('label_file_id')->pluck('label_file_id'), ...$of('customs_documents')->pluck('stored_file_id'));
            $of('carrier_shipments')->update(['label_file_id' => null]);
            $of('customs_documents')->delete();

            foreach (['from', 'to'] as $end) {
                $of('custody_events')->whereIn("{$end}_type", $sides)->update(["{$end}_name" => self::GONE, 'note' => null]);
            }

            if ($receiver) {
                array_push($files, ...$of('proofs_of_delivery')->pluck('signature_file_id'), ...$of('proofs_of_delivery')->pluck('photo_file_id'), ...$of('returns')->pluck('signature_file_id'), ...$of('shipment_attachments')->pluck('stored_file_id'));
                $of('proofs_of_delivery')->update(['recipient' => self::GONE, 'relation' => null, 'signature_file_id' => null, 'photo_file_id' => null, 'latitude' => null, 'longitude' => null, 'note' => null]);
                $of('returns')->update(['signature_file_id' => null, 'handed_to' => null, 'note' => null, 'merchant_note' => null]);
                $of('shipment_attachments')->delete();
                $of('delivery_attempts')->update(['note' => null, 'latitude' => null, 'longitude' => null]);
                $of('delivery_codes')->delete();
                $of('shipment_events')->update(['received_by' => null, 'remarks' => null, 'latitude' => null, 'longitude' => null]);
                $of('run_stops')->update(['note' => null]);
            }

            StoredFile::query()->whereIn('id', array_filter($files))->get()->each($this->storage->delete(...));
        });

        $this->sheets($ids);
    }

    /** @param  list<int>  $ids  An uploaded sheet goes as soon as one person on it does. Its rows are booked already. */
    private function sheets(array $ids): void
    {
        $tenant = $this->context->idOrFail();
        DB::transaction(function () use ($ids, $tenant) {
            $imports = DB::table('imports')->where('tenant_id', $tenant)->whereNotNull('finished_at')->whereNotNull('stored_file_id')
                ->whereIn('id', DB::table('import_rows')->where('tenant_id', $tenant)->whereIn('shipment_id', $ids)->select('import_id'))->pluck('stored_file_id', 'id')->all();
            DB::table('imports')->where('tenant_id', $tenant)->whereIn('id', array_keys($imports))->update(['stored_file_id' => null]);
            StoredFile::query()->whereIn('id', $imports)->get()->each($this->storage->delete(...));
        });
    }
}
