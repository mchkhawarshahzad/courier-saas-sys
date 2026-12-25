<?php

namespace Database\Seeders;

use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\BranchManager;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\CounterDesk;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\OperationsSettings;
use App\Modules\Shipments\ShipmentBooker;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Branches, merchants, rates and a few weeks of shipments for a demo company. People and addresses are invented. */
class DemoShipments
{
    /** slug => dial code, postcode start, branches [code, name, city, type], first names, last names, streets, price factor, shipments */
    private const COMPANIES = [
        'karakoram' => ['+92 300', '5', [['LHE', 'Lahore Head Office', 'Lahore', 'head_office'], ['RWP', 'Rawalpindi Hub', 'Rawalpindi', 'hub'], ['FSD', 'Faisalabad', 'Faisalabad', 'branch'], ['MUX', 'Multan', 'Multan', 'branch'], ['KHI', 'Karachi', 'Karachi', 'branch']], ['Ayesha', 'Hamza', 'Fatima', 'Usman', 'Zainab', 'Imran', 'Hira', 'Tariq'], ['Khan', 'Malik', 'Butt', 'Sheikh', 'Raza', 'Iqbal'], ['Mall Road', 'Garden Town', 'Civil Lines', 'Canal View', 'Satellite Town'], 60, 170],
        'baltica' => ['+48 600', '8', [['GDY', 'Gdynia', 'Gdynia', 'head_office'], ['POZ', 'Poznan Hub', 'Poznan', 'hub'], ['KRK', 'Krakow', 'Krakow', 'branch']], ['Anna', 'Marek', 'Ewa', 'Tomasz', 'Kasia', 'Pawel'], ['Nowak', 'Wojcik', 'Mazur', 'Krol', 'Lis'], ['Portowa', 'Lipowa', 'Dluga', 'Morska'], 4, 60],
        'delta-parcel' => ['+20 100', '2', [['ALX', 'Alexandria', 'Alexandria', 'head_office']], ['Youssef', 'Nour', 'Karim', 'Salma'], ['Adel', 'Fathy', 'Mansour'], ['Corniche Road', 'Station Square'], 10, 25],
    ];

    private Randomizer $random;

    public function __construct(
        private readonly TenantContext $context, private readonly BranchManager $branches, private readonly MerchantManager $merchants,
        private readonly OperationsSettings $operations, private readonly ShipmentBooker $booker, private readonly CounterDesk $desk, private readonly StatusMachine $machine,
    ) {}

    public function build(Tenant $tenant, Carbon $real): void
    {
        if (! isset(self::COMPANIES[$tenant->slug])) {
            return;
        }

        $this->random = new Randomizer(new Mt19937(crc32($tenant->slug)));
        $this->context->run($tenant, function () use ($tenant, $real) {
            [$dial, $post, $places, $first, $last, $streets, $factor, $count] = self::COMPANIES[$tenant->slug];
            $owner = User::query()->oldest('id')->firstOrFail();
            Carbon::setTestNow($real->copy()->subDays(46)->setTime(8, 0));
            $address = fn (string $city) => ['line1' => $this->random->getInt(2, 180).' '.$this->pick($streets), 'city' => $city, 'postal_code' => $post.$this->random->getInt(1000, 9999), 'country' => $tenant->country];
            $phone = fn () => $dial.' '.$this->random->getInt(1000000, 9999999);
            $branches = [];

            foreach ($places as [$code, $name, $city, $type]) {
                $branches[] = $this->branches->create($owner, [
                    'code' => $code, 'name' => $name, 'type' => $type, 'phone' => $phone(), ...$address($city), 'parent_id' => $branches[0]->id ?? null,
                    'opening_hours' => [...array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], ['09:00', '18:00']), 'sat' => ['10:00', '15:00'], 'sun' => null],
                ], [['country' => $tenant->country, 'city' => $city, 'postal_prefix' => null, 'pickup' => true, 'delivery' => true]]);
            }

            app(BranchAccess::class)->assign($owner, User::query()->where('name', 'Peter Novak')->firstOrFail(), [$branches[0]->ulid => 'branch']);
            $services = ServiceType::query()->get()->keyBy('code');

            foreach (['STD' => 1, 'EXP' => 2] as $code => $times) {
                $price = fn (float $n) => number_format($n * $factor * $times, 2, '.', '');
                $this->operations->saveRates($services[$code], 'domestic', [['weight_to' => '1', 'amount' => $price(4)], ['weight_to' => '3', 'amount' => $price(6)], ['weight_to' => '10', 'amount' => $price(12)], ['weight_to' => null, 'amount' => $price(12), 'per_extra_kg' => $price(1.1)]]);
            }

            $this->operations->saveSettings(['fuel_percent' => '8', 'insurance_percent' => '1', 'cod_fee_percent' => '1.5', 'cod_fee_minimum' => (string) $factor, 'tax_name' => 'VAT', 'tax_percent' => '15']);
            $merchants = [];

            foreach ([['Juniper Home', 'account'], ['Bright Books', 'cash'], ['Northlight Electronics', 'account'], ['Willow Pharmacy', 'cash']] as $i => [$name, $billing]) {
                $city = $places[$i % count($places)][2];
                $merchants[] = $this->merchants->create($owner, ['business_name' => $name, 'contact_name' => $this->pick($first).' '.$this->pick($last), 'phone' => $phone(), 'email' => Str::slug($name).'@example.com', ...$address($city), 'billing_type' => $billing]);
            }

            $catalogue = app(BookingCatalogue::class);
            $times = [];

            for ($i = 0; $i < $count; $i++) {
                // More in recent weeks, during opening hours.
                $times[] = $real->copy()->subMinutes((int) (44 * 1440 * (1 - sqrt($this->random->getInt(1, 1000) / 1000))))->setTime($this->random->getInt(4, 12), $this->random->getInt(0, 59));
            }

            foreach (collect($times)->filter(fn ($t) => $t->lessThan($real))->sort()->values() as $i => $time) {
                Carbon::setTestNow($time);
                $merchant = $this->random->getInt(1, 100) <= 55 ? $this->pick($merchants) : null;
                $origin = $this->pick($branches);
                $to = $this->pick($branches);
                $service = $this->random->getInt(1, 4) === 1 ? 'EXP' : 'STD';
                $person = fn (string $city) => ['name' => $this->pick($first).' '.$this->pick($last), 'phone' => $phone(), ...$address($city)];
                $cod = $this->random->getInt(1, 100) <= 40 ? (string) ($this->random->getInt(8, 90) * $factor) : null;
                $input = [
                    'merchant' => $merchant?->ulid, 'order_ref' => $merchant ? 'ORD-'.(20400 + $i) : null, 'service' => $services[$service]->ulid,
                    'category' => $this->pick($catalogue->categories->all())->ulid, 'origin_branch' => $origin->ulid,
                    'payment_method' => $merchant?->billing_type === 'account' ? 'account' : ($cod ? 'receiver_pays' : 'sender_cash'), 'cod_amount' => $cod, 'declared_value' => $cod, 'insured' => $cod !== null && $i % 3 === 0,
                    'sender' => $merchant ? BookingRules::senderFrom($merchant) : $person($origin->city), 'receiver' => $person($to->city),
                    'pieces' => array_fill(0, $i % 9 === 0 ? 2 : 1, ['weight' => (string) ($this->random->getInt(2, 90) / 10), 'length' => '30', 'width' => '20', 'height' => (string) $this->random->getInt(5, 25), 'contents' => $this->pick(['Clothing', 'Books', 'Phone accessories', 'Spare parts', 'Documents', 'Kitchenware'])]),
                ];
                $operation = (string) Str::uuid();
                $shipment = $merchant ? $this->booker->book($input, $owner, 'panel', $operation, $catalogue) : $this->desk->accept($input, $owner, $operation);
                $this->travel($shipment, $owner, $origin->id === $to->id, $service === 'EXP' ? 0.4 : 1, $real, $origin, $to);
            }
        });
    }

    /** Moves a shipment along at a believable pace, as far as it has come by today. */
    private function travel(Shipment $shipment, User $user, bool $local, float $pace, Carbon $real, mixed $origin, mixed $to): void
    {
        $fate = $this->random->getInt(1, 100);

        if ($fate <= 3) {
            $steps = $shipment->status === 'booked' ? [['cancelled', 4, null, 'Sender changed their mind']] : [['on_hold', 5, null, 'Waiting for the full address']];
        } else {
            $steps = $shipment->status === 'booked' ? [['received_origin', 5, $origin, null]] : [];
            $steps = [...$steps, ...($local ? [] : [['sorting', 2, $origin, null], ['dispatched_origin', 4, null, null], ['in_transit', 3, null, null], ['received_destination', 14, $to, null]]), ['out_for_delivery', 12, null, null]];
            $steps = [...$steps, ...match (true) {
                $fate <= 6 => [['delivery_failed', 5, null, 'Receiver refused the parcel'], ['return_initiated', 20, null, 'Sender asked for it back'], ['returning', 10, null, null], ['returned', 30, null, null]],
                $fate <= 9 => [['delivery_failed', 5, null, 'Address does not exist']],
                $fate <= 18 => [['delivery_attempted', 5, null, 'Nobody at home'], ['out_for_delivery', 20, null, null], ['delivered', 4, null, null]],
                $fate === 19 && ! $local => [['lost', 90, null, 'Missing after the last inventory']],
                default => [['delivered', 4, null, null]],
            }];
        }

        foreach ($steps as [$status, $hours, $branch, $remarks]) {
            $at = now()->addMinutes((int) ($hours * 60 * $pace * $this->random->getInt(60, 170) / 100));

            if ($at->greaterThan($real)) {
                return;
            }

            Carbon::setTestNow($at);
            $this->machine->move($shipment, $status, $user, [
                'operation_id' => (string) Str::uuid(), 'branch' => $branch, 'remarks' => $remarks, 'received_by' => $status === 'delivered' ? $shipment->receiver_name : null,
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  array<T>  $from
     * @return T
     */
    private function pick(array $from): mixed
    {
        return array_values($from)[$this->random->getInt(0, count($from) - 1)];
    }
}
