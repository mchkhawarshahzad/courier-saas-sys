<?php

namespace App\Modules\Shipments;

use App\Modules\Finance\Accounts;
use App\Modules\Pricing\RateCards;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\ShipmentStatus;
use App\Modules\Shipments\Models\ShipmentStatusRule;
use App\Modules\Shipments\Models\ShippingSettings;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What a new company starts with: 22 statuses and their allowed steps, two
 * services, three parcel categories and an empty price list. Prices are the company's own.
 */
class OperationsDefaults
{
    private const HANDLE = 'shipments.handle';

    private const DELIVER = 'shipments.deliver';

    private const PROBLEM = 'shipments.exceptions';

    public function __construct(private readonly TenantContext $context) {}

    /** Safe to run again: a company that already has statuses is left alone. */
    public function install(Tenant $tenant): bool
    {
        return $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            if (ShipmentStatus::query()->exists()) {
                return false;
            }

            foreach (array_values(self::statuses()) as $i => [$code, $label, $public, $category, $permission, $visible, $remarks]) {
                ShipmentStatus::create([
                    'code' => $code, 'label' => $label, 'public_label' => $public, 'category' => $category, 'permission' => $permission,
                    'is_public' => $visible, 'needs_remarks' => $remarks, 'is_system' => true, 'sort_order' => ($i + 1) * 10,
                ]);
            }

            foreach (self::rules() as $from => $targets) {
                foreach ($targets as $to) {
                    ShipmentStatusRule::create(['from_status' => $from, 'to_status' => rtrim($to, '*'), 'same_branch_only' => str_ends_with($to, '*')]);
                }
            }

            ShippingSettings::current();

            // Present from the start, so the first bookings do not all try to create them.
            foreach (['tracking', 'awb', 'merchant', 'run', 'bag', 'manifest', 'trip', 'return', 'invoice', 'credit_note', 'debit_note', 'payment', 'payout', 'settlement', 'batch', 'cash', 'expense'] as $scope) {
                DB::table('tracking_sequences')->insertOrIgnore(['tenant_id' => $tenant->id, 'scope' => $scope, 'next_value' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }

            ServiceType::create(['code' => 'STD', 'name' => 'Standard', 'transit_hours' => 72]);
            ServiceType::create(['code' => 'EXP', 'name' => 'Express', 'transit_hours' => 24, 'is_priority' => true]);

            // Not offered until the company has prices for them.
            foreach ([['SDD', 'Same day', 12, true], ['NDD', 'Next day', 36, true], ['ECO', 'Economy', 120, false]] as [$code, $name, $hours, $priority]) {
                ServiceType::create(['code' => $code, 'name' => $name, 'transit_hours' => $hours, 'is_priority' => $priority, 'is_active' => false]);
            }

            foreach (['Documents', 'Parcel', 'Fragile'] as $name) {
                ParcelCategory::create(['name' => $name]);
            }

            app(Accounts::class)->install();
            app(RateCards::class)->create('Standard prices', $tenant->currency);

            return true;
        }));
    }

    /** @return list<array{string, string, string, C, string, bool, bool}> code, label, what customers read, category, permission, shown to customers, remarks required */
    public static function statuses(): array
    {
        return [
            ['booked', 'Booking created', 'Shipment booked', C::Booked, self::HANDLE, true, false],
            ['pickup_requested', 'Pickup requested', 'Pickup requested', C::Pickup, self::DELIVER, true, false],
            ['pickup_assigned', 'Pickup assigned', 'Pickup scheduled', C::Pickup, self::DELIVER, true, false],
            ['picked_up', 'Picked up', 'Picked up', C::Pickup, self::DELIVER, true, false],
            ['received_origin', 'Received at origin', 'Received at our branch', C::Facility, self::HANDLE, true, false],
            ['sorting', 'Sorting', 'Being sorted', C::Facility, self::HANDLE, false, false],
            ['bagged', 'Bagged', 'Being sorted', C::Facility, self::HANDLE, false, false],
            ['dispatched_origin', 'Dispatched from origin', 'On its way', C::Transit, self::HANDLE, true, false],
            ['in_transit', 'In transit', 'In transit', C::Transit, self::HANDLE, true, false],
            ['received_hub', 'Received at destination hub', 'Arrived at a sorting hub', C::Facility, self::HANDLE, true, false],
            ['received_destination', 'Received at destination branch', 'Arrived at the delivery branch', C::Facility, self::HANDLE, true, false],
            ['out_for_delivery', 'Out for delivery', 'Out for delivery', C::OutForDelivery, self::DELIVER, true, false],
            ['delivery_attempted', 'Delivery attempted', 'Delivery attempted', C::Failed, self::DELIVER, true, true],
            ['delivery_failed', 'Delivery failed', 'Could not be delivered', C::Failed, self::DELIVER, true, true],
            ['delivered', 'Delivered', 'Delivered', C::Delivered, self::DELIVER, true, false],
            ['on_hold', 'On hold', 'On hold', C::Held, self::PROBLEM, true, true],
            ['return_initiated', 'Return initiated', 'Return started', C::Returning, self::PROBLEM, true, true],
            ['returning', 'Returning to sender', 'Returning to sender', C::Returning, self::PROBLEM, true, false],
            ['returned', 'Returned to sender', 'Returned to sender', C::Returned, self::PROBLEM, true, false],
            ['damaged', 'Damaged', 'Being checked', C::Damaged, self::PROBLEM, false, true],
            ['lost', 'Lost', 'Please contact us', C::Lost, self::PROBLEM, true, true],
            ['cancelled', 'Cancelled', 'Cancelled', C::Cancelled, 'shipments.cancel', true, true],
        ];
    }

    /** @return array<string, list<string>> "*" allows the step only when origin and destination are the same branch */
    public static function rules(): array
    {
        return [
            'booked' => ['pickup_requested', 'received_origin', 'on_hold', 'cancelled'],
            'pickup_requested' => ['pickup_assigned', 'received_origin', 'cancelled'],
            'pickup_assigned' => ['picked_up', 'pickup_requested', 'cancelled'],
            'picked_up' => ['received_origin', 'lost', 'damaged'],
            'received_origin' => ['sorting', 'out_for_delivery*', 'on_hold', 'return_initiated'],
            'sorting' => ['bagged', 'dispatched_origin', 'in_transit', 'on_hold', 'damaged', 'lost'],
            'bagged' => ['dispatched_origin', 'in_transit', 'sorting'],
            'dispatched_origin' => ['in_transit', 'received_hub', 'received_destination', 'lost'],
            'in_transit' => ['received_hub', 'received_destination', 'lost', 'damaged'],
            'received_hub' => ['sorting', 'in_transit', 'received_destination', 'on_hold', 'return_initiated', 'damaged'],
            'received_destination' => ['out_for_delivery', 'on_hold', 'return_initiated', 'damaged', 'lost'],
            'out_for_delivery' => ['delivered', 'delivery_attempted', 'delivery_failed', 'received_destination', 'lost', 'damaged'],
            'delivery_attempted' => ['out_for_delivery', 'on_hold', 'delivery_failed', 'received_destination'],
            'delivery_failed' => ['out_for_delivery', 'on_hold', 'return_initiated'],
            'on_hold' => ['return_initiated', 'cancelled'],
            'return_initiated' => ['returning', 'on_hold'],
            'returning' => ['returned', 'lost', 'damaged'],
            'damaged' => ['return_initiated', 'returned', 'delivered'],
        ];
    }
}
