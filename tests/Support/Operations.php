<?php

namespace Tests\Support;

use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\BranchManager;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Pricing\RateCards;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Str;

/** A company with branches and rates, set up through the classes the screens use. */
trait Operations
{
    protected function branch(Tenant $tenant, string $code, string $city = 'Lahore', ?Branch $under = null): Branch
    {
        return $this->in($tenant, fn () => app(BranchManager::class)->create($this->owner($tenant), [
            'code' => $code, 'name' => "{$code} office", 'type' => 'branch', 'line1' => '1 Main Road', 'city' => $city, 'country' => 'PK', 'parent_id' => $under?->id,
        ], [['country' => 'PK', 'city' => $city, 'postal_prefix' => null, 'pickup' => true, 'delivery' => true]]));
    }

    /** Up to 1 kg 200, up to 5 kg 350, then 350 + 40 per kg. Fuel 7.5%, COD 1.5% (at least 50), insurance 1%, tax 16%. */
    protected function rates(Tenant $tenant): void
    {
        $this->in($tenant, fn () => TaxRate::create(['name' => 'GST', 'percent' => '16']));
        $this->prices($tenant, [['weight_to' => '1', 'amount' => '200'], ['weight_to' => '5', 'amount' => '350'], ['weight_to' => null, 'amount' => '350', 'per_step' => '40']]);
    }

    /** Publishes a price list from today on, with one price for the standard service anywhere in the country. */
    protected function prices(Tenant $tenant, array $slabs, array $surcharges = ['fuel' => '7.5', 'cod' => '1.5', 'insurance' => '1'], array $rule = []): RateCardVersion
    {
        return $this->in($tenant, function () use ($tenant, $slabs, $surcharges, $rule) {
            $cards = app(RateCards::class);
            $card = RateCard::query()->whereNull('merchant_id')->first() ?? $cards->create('Standard prices', $tenant->currency);
            $draft = $cards->draft($card);
            $kinds = ['fuel' => ['Fuel surcharge', 'freight', null], 'cod' => ['Cash on delivery fee', 'cod', '50'], 'insurance' => ['Insurance', 'value', null]];
            $cards->save($draft, [
                'weight_step' => '0.500', 'rules' => [['service' => ServiceType::query()->where('code', 'STD')->value('ulid'), 'scope' => 'domestic', 'slabs' => $slabs, ...$rule]],
                'surcharges' => array_map(fn ($kind, $value) => ['kind' => $kind, 'name' => $kinds[$kind][0], 'basis' => $kinds[$kind][1], 'minimum' => $kinds[$kind][2], 'value' => $value], array_keys($surcharges), $surcharges),
            ]);
            $cards->publish($draft, $this->owner($tenant), now($tenant->timezone)->toDateString());

            return $draft;
        });
    }

    protected function merchant(Tenant $tenant, array $data = []): Merchant
    {
        return $this->in($tenant, fn () => app(MerchantManager::class)->create($this->owner($tenant), [
            'business_name' => 'Juniper Home', 'contact_name' => 'Ayesha Khan', 'phone' => '+92 300 1112223', 'line1' => '5 Garden Town', 'city' => 'Lahore', 'country' => 'PK', 'billing_type' => 'cash', ...$data,
        ]));
    }

    protected function assign(Tenant $tenant, User $user, array $scopes): void
    {
        $this->in($tenant, fn () => app(BranchAccess::class)->assign($this->owner($tenant), $user, $scopes));
        app()->forgetScopedInstances();
    }

    /** A person of a merchant, with a password. */
    protected function portalUser(Tenant $tenant, Merchant $merchant, string $role = 'merchant_admin', string $name = 'Nadia Rahman'): User
    {
        return $this->in($tenant, function () use ($merchant, $role, $name) {
            $user = User::create(['type' => UserType::Merchant, 'merchant_id' => $merchant->id, 'name' => $name, 'email' => Str::slug($name).uniqid().'@merchant.example', 'password' => self::PASSWORD, 'email_verified_at' => now()]);
            $user->setRoles([Role::query()->where('key', $role)->firstOrFail()]);

            return $user;
        });
    }

    protected function customer(Tenant $tenant, string $name = 'Omid Sattar'): User
    {
        return $this->in($tenant, fn () => User::create(['type' => UserType::Customer, 'name' => $name, 'email' => Str::slug($name).uniqid().'@customer.example', 'password' => self::PASSWORD, 'email_verified_at' => now()]));
    }

    /** What the booking form sends. */
    protected function bookingInput(Tenant $tenant, Branch $origin, array $change = []): array
    {
        $person = fn (string $name, string $city) => ['name' => $name, 'company' => null, 'phone' => '+92 300 5550101', 'email' => null, 'line1' => '12 Mall Road', 'line2' => null, 'city' => $city, 'state' => null, 'postal_code' => null, 'country' => 'PK'];

        return array_replace_recursive([
            'sender' => $person('Sana Sender', 'Lahore'), 'receiver' => $person('Rafiq Receiver', 'Karachi'),
            'service' => $this->in($tenant, fn () => ServiceType::query()->where('code', 'STD')->value('ulid')), 'origin_branch' => $origin->ulid,
            'payment_method' => 'sender_cash', 'pieces' => [['weight' => '2.2', 'length' => null, 'width' => null, 'height' => null, 'contents' => 'Books']],
        ], $change);
    }

    protected function book(Tenant $tenant, Branch $origin, array $change = [], ?User $actor = null): Shipment
    {
        return $this->in($tenant, fn () => app(ShipmentBooker::class)->book($this->bookingInput($tenant, $origin, $change), $actor ?? $this->owner($tenant), 'panel', (string) Str::uuid()));
    }

    protected function move(Tenant $tenant, Shipment $shipment, string $to, ?Branch $branch = null, array $more = []): Shipment
    {
        return $this->in($tenant, function () use ($tenant, $shipment, $to, $branch, $more) {
            app(StatusMachine::class)->move($shipment, $to, $this->owner($tenant), ['operation_id' => (string) Str::uuid(), 'branch' => $branch, 'remarks' => 'A reason', 'received_by' => 'Rafiq', 'cause' => 'delivery', ...$more]);

            return $shipment;
        });
    }

    protected function deliver(Tenant $tenant, Shipment $shipment, Branch $origin, Branch $to): Shipment
    {
        foreach ([['received_origin', $origin], ['sorting', $origin], ['dispatched_origin', null], ['received_destination', $to], ['out_for_delivery', null], ['delivered', null]] as [$status, $branch]) {
            $this->move($tenant, $shipment, $status, $branch);
        }

        return $shipment;
    }
}
