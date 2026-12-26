<?php

namespace App\Modules\Onboarding;

use App\Modules\Branches\BranchManager;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** A first shipment to try everything with, from the company to itself, so nobody else gets a message about it. */
class SampleShipment
{
    public const REFERENCE = 'SAMPLE';

    public function __construct(private readonly TenantContext $context, private readonly BranchManager $branches, private readonly ShipmentBooker $booker) {}

    public function existing(): ?Shipment
    {
        return Shipment::query()->where('order_ref', self::REFERENCE)->first();
    }

    public function book(User $actor): Shipment
    {
        return DB::transaction(function () use ($actor) {
            $tenant = $this->context->tenantOrFail();
            $tenant->newQuery()->whereKey($tenant->id)->lockForUpdate()->first();

            if ($shipment = $this->existing()) {
                return $shipment;
            }

            $place = ['line1' => (string) $tenant->address, 'city' => (string) $tenant->city, 'country' => $tenant->country];
            $branch = Branch::query()->where('is_active', true)->orderBy('id')->first() ?? $this->branches->create($actor, [
                'code' => 'MAIN', 'name' => __('Main office'), 'type' => 'head_office', 'phone' => $tenant->phone, 'email' => $tenant->email, ...$place,
            ], [['country' => $tenant->country, 'city' => (string) $tenant->city]]);
            $company = ['name' => $tenant->name, 'company' => null, 'phone' => (string) $tenant->phone, 'email' => $tenant->email, 'line2' => null, 'state' => null, 'postal_code' => null, ...$place];

            return $this->booker->book([
                'sender' => $company, 'receiver' => $company, 'order_ref' => self::REFERENCE, 'service' => ServiceType::query()->where('is_active', true)->orderBy('id')->value('ulid'),
                'origin_branch' => $branch->ulid, 'destination_branch' => $branch->ulid, 'payment_method' => 'sender_cash', 'freight' => '0', 'instructions' => __('A sample. Cancel it when you have seen enough.'),
                'pieces' => [['weight' => '1', 'length' => null, 'width' => null, 'height' => null, 'contents' => __('Sample')]],
            ], $actor, 'panel', "sample-{$tenant->ulid}");
        });
    }
}
