<?php

namespace App\Modules\Messaging;

use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Called inside the transaction of what happened. Telling others about it comes after the commit. */
class Happenings
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data */
    public function add(string $kind, ?int $merchant, int $subject, array $data = []): void
    {
        $this->addMany($kind, [[$merchant, $subject, $data]]);
    }

    /** @param  list<array{0: int|null, 1: int, 2: array<string, mixed>}>  $rows  merchant, subject, data */
    public function addMany(string $kind, array $rows): void
    {
        $tenant = $this->context->idOrFail();

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('happenings')->insert(array_map(fn ($r) => [
                'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'kind' => $kind, 'merchant_id' => $r[0], 'subject_id' => $r[1], 'data' => json_encode((object) $r[2]), 'created_at' => now(),
            ], $chunk));
        }

        DB::afterCommit(fn () => SpreadHappenings::dispatch($tenant));
    }

    /** The message for people that belongs to a step of a shipment, if there is one. */
    public static function eventFor(string $status, StatusCategory $category, StatusCategory $before): ?string
    {
        return match (true) {
            $status === 'picked_up' => 'pickup.confirmed',
            $status === 'dispatched_origin' => 'shipment.dispatched',
            $category === StatusCategory::Transit => $before === StatusCategory::Transit ? null : 'shipment.in_transit',
            $category === StatusCategory::OutForDelivery => 'shipment.out_for_delivery',
            $category === StatusCategory::Delivered => 'shipment.delivered',
            $category === StatusCategory::Failed => 'shipment.failed',
            $category === StatusCategory::Returning && $before !== StatusCategory::Returning => 'return.started',
            default => null,
        };
    }

    /** @param  Shipment  $s  after the change */
    public function moved(Shipment $s, StatusCategory $before, string $kind, ?string $city): void
    {
        $this->add('shipment.status_changed', $s->merchant_id, $s->id, [
            'status' => $s->status, 'group' => $s->category->value, 'at' => $s->status_changed_at->timestamp, 'city' => $city,
            // A correction tells programs what is true now, but nobody gets a second message.
            'event' => $kind === 'status' ? self::eventFor($s->status, $s->category, $before) : null,
        ]);
    }
}
