<?php

namespace Database\Seeders;

use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\BranchManager;
use App\Modules\Hub\ScanDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Pricing\RateCards;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\CounterDesk;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\ShipmentBooker;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Branches, merchants, rates and a few weeks of shipments for a demo company. People and addresses are invented. */
class DemoShipments
{
    /** slug => dial code, postcode start, branches [code, name, city, type], first names, last names, streets, price factor, shipments */
    private const COMPANIES = [
        'karakoram' => ['+92 300', '5', [['LHE', 'Lahore Head Office', 'Lahore', 'head_office'], ['RWP', 'Rawalpindi Hub', 'Rawalpindi', 'hub'], ['FSD', 'Faisalabad', 'Faisalabad', 'branch'], ['MUX', 'Multan', 'Multan', 'branch'], ['KHI', 'Karachi', 'Karachi', 'branch']], ['Ayesha', 'Hamza', 'Fatima', 'Usman', 'Zainab', 'Imran', 'Hira', 'Tariq'], ['Khan', 'Malik', 'Butt', 'Sheikh', 'Raza', 'Iqbal'], ['Mall Road', 'Garden Town', 'Civil Lines', 'Canal View', 'Satellite Town'], 60, 120],
        'baltica' => ['+48 600', '8', [['GDY', 'Gdynia', 'Gdynia', 'head_office'], ['POZ', 'Poznan Hub', 'Poznan', 'hub'], ['KRK', 'Krakow', 'Krakow', 'branch']], ['Anna', 'Marek', 'Ewa', 'Tomasz', 'Kasia', 'Pawel'], ['Nowak', 'Wojcik', 'Mazur', 'Krol', 'Lis'], ['Portowa', 'Lipowa', 'Dluga', 'Morska'], 4, 32],
        'delta-parcel' => ['+20 100', '2', [['ALX', 'Alexandria', 'Alexandria', 'head_office']], ['Youssef', 'Nour', 'Karim', 'Salma'], ['Adel', 'Fathy', 'Mansour'], ['Corniche Road', 'Station Square'], 10, 14],
    ];

    private const RIDERS = [
        'karakoram' => ['Adeel Aslam', 'Waqas Javed', 'Junaid Akram', 'Shahid Nawaz', 'Farhan Siddiq', 'Rehan Dar'], 'baltica' => ['Igor Zawada', 'Lena Sikora', 'Adam Wilk'], 'delta-parcel' => ['Tamer Saad'],
    ];

    private Randomizer $random;

    public function __construct(
        private readonly TenantContext $context, private readonly BranchManager $branches, private readonly MerchantManager $merchants,
        private readonly RateCards $cards, private readonly ShipmentBooker $booker, private readonly CounterDesk $desk, private readonly DemoNetwork $network, private readonly DemoFinance $finance, private readonly DemoAdvanced $advanced,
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
            Carbon::setTestNow($real->copy()->subDays(31)->setTime(8, 0));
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
            ServiceType::query()->where('code', 'EXP')->update(['scope' => 'both']);
            $services = ServiceType::query()->get()->keyBy('code');

            $money = fn (float $n) => number_format($n * $factor, 2, '.', '');
            $rules = [];

            foreach (['STD' => 1, 'EXP' => 2] as $code => $times) {
                $rules[] = ['service' => $services[$code]->ulid, 'scope' => 'domestic', 'extra_piece' => $money(0.5 * $times), 'slabs' => [
                    ['weight_to' => '1', 'amount' => $money(4 * $times)], ['weight_to' => '3', 'amount' => $money(6 * $times)], ['weight_to' => '10', 'amount' => $money(12 * $times)], ['weight_to' => null, 'amount' => $money(12 * $times), 'step' => '1', 'per_step' => $money(1.1 * $times)],
                ]];
            }

            $rules[] = ['service' => $services['EXP']->ulid, 'scope' => 'international', 'extra_piece' => $money(4), 'slabs' => [['weight_to' => '1', 'amount' => $money(22)], ['weight_to' => null, 'amount' => $money(22), 'step' => '0.5', 'per_step' => $money(5)]]];
            $prices = $this->cards->draft(RateCard::query()->firstOrFail());
            $this->cards->save($prices, ['weight_step' => '0.500', 'note' => null, 'rules' => $rules, 'surcharges' => [
                ['kind' => 'fuel', 'name' => 'Fuel surcharge', 'basis' => 'freight', 'value' => '8'], ['kind' => 'cod', 'name' => 'Cash on delivery fee', 'basis' => 'cod', 'value' => '1.5', 'minimum' => $money(1)],
                ['kind' => 'insurance', 'name' => 'Insurance', 'basis' => 'value', 'value' => '1'], ['kind' => 'return', 'name' => 'Return charge', 'basis' => 'freight', 'value' => '50'],
            ]]);
            $this->cards->publish($prices, $owner, now($tenant->timezone)->toDateString());
            TaxRate::create(['name' => 'VAT', 'percent' => '15']);
            $merchants = [];

            foreach ([['Juniper Home', 'account'], ['Bright Books', 'cash'], ['Northlight Electronics', 'account'], ['Willow Pharmacy', 'cash']] as $i => [$name, $billing]) {
                $city = $places[$i % count($places)][2];
                $merchants[] = $this->merchants->create($owner, ['business_name' => $name, 'contact_name' => $this->pick($first).' '.$this->pick($last), 'phone' => $phone(), 'email' => Str::slug($name).'@example.com', ...$address($city), 'billing_type' => $billing]);
            }

            $catalogue = app(BookingCatalogue::class);
            $this->network->hire($branches, self::RIDERS[$tenant->slug], $owner, $this->random, $tenant->slug);
            Auth::guard('web')->setUser($owner);
            $this->finance->open($owner, $merchants, $factor);
            $this->advanced->agree($tenant, $owner, $branches, $services, $factor);
            $today = $real->copy()->setTimezone($tenant->timezone)->startOfDay();
            $days = [];

            for ($i = 0; $i < $count; $i++) {
                // More in recent weeks, during opening hours.
                $days[(int) (29 * (1 - sqrt($this->random->getInt(1, 1000) / 1000)))][] = $this->random->getInt(540, 940);
            }

            // Enough for the runs and vans of today.
            foreach ([1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0] as $ago) {
                $days[$ago][] = $this->random->getInt(540, $ago ? 940 : 720);
            }

            $book = function (int $minute, ?array $route = null) use ($merchants, $branches, $services, $catalogue, $owner, $first, $last, $phone, $address, $factor, $tenant) {
                static $n = 0;
                $i = $n++;
                $merchant = $this->random->getInt(1, 100) <= 55 && $route === null ? $this->pick($merchants) : null;
                $origin = $merchant ? collect($branches)->firstWhere('city', $merchant->city) : ($route[0] ?? $this->pick($branches));
                $to = $route[1] ?? $this->pick($branches);
                $service = $this->random->getInt(1, 4) === 1 ? 'EXP' : 'STD';
                $person = fn (string $city) => ['name' => $this->pick($first).' '.$this->pick($last), 'phone' => $phone(), ...$address($city)];
                $cod = $this->random->getInt(1, 100) <= 40 ? (string) ($this->random->getInt(8, 90) * $factor) : null;
                $local = now($tenant->timezone);
                $input = [
                    'merchant' => $merchant?->ulid, 'order_ref' => $merchant ? 'ORD-'.(20400 + $i) : null, 'service' => $services[$service]->ulid,
                    'category' => $this->pick($catalogue->categories->all())->ulid, 'origin_branch' => $origin->ulid,
                    'payment_method' => $merchant?->billing_type === 'account' ? 'account' : ($cod ? 'receiver_pays' : 'sender_cash'), 'cod_amount' => $cod, 'declared_value' => $cod, 'insured' => $cod !== null && $i % 3 === 0,
                    'sender' => $merchant ? BookingRules::senderFrom($merchant) : $person($origin->city), 'receiver' => $person($to->city),
                    'pickup_date' => $merchant && $i % 5 < 3 ? ($minute < 660 ? $local : $local->copy()->addDay())->toDateString() : null,
                    'pieces' => array_fill(0, $i % 9 === 0 ? 2 : 1, ['weight' => (string) ($this->random->getInt(2, 90) / 10), 'length' => '30', 'width' => '20', 'height' => (string) $this->random->getInt(5, 25), 'contents' => $this->pick(['Clothing', 'Books', 'Phone accessories', 'Spare parts', 'Documents', 'Kitchenware'])]),
                ];
                $operation = (string) Str::uuid();
                $shipment = $merchant ? $this->booker->book($input, $owner, 'panel', $operation, $catalogue) : $this->desk->accept($input, $owner, $operation);
                $this->network->place($shipment, $to);
                $this->network->mayStop($shipment->refresh());

                // Merchants who did not ask for a pickup bring their parcels in.
                if ($merchant && $input['pickup_date'] === null) {
                    $this->network->at($minute + 45, function () use ($shipment, $origin, $owner) {
                        foreach ($shipment->refresh()->isClosed() ? [] : $shipment->pieces()->pluck('barcode') as $barcode) {
                            app(ScanDesk::class)->receive($owner, $origin, $barcode, (string) Str::uuid());
                        }
                    });
                }
            };

            // Whatever chance brings, today one van is on its way and one manifest is being made.
            $certain = count($branches) < 3 ? [] : array_map(fn (int $i) => [600 + $i, fn () => $book(600, [$branches[$i], $branches[$i ? 0 : count($branches) - 1]])], [0, 2]);

            for ($ago = 29; $ago >= 0; $ago--) {
                // One commit a day instead of one for every scan.
                DB::transaction(fn () => $this->network->day($today->copy()->subDays($ago), [...array_map(fn (int $minute) => [$minute, fn () => $book($minute)], $days[$ago] ?? []), ...($ago ? [] : $certain)], $ago === 0 ? $real->copy() : null, fn () => $this->finance->day($ago, $this->network)));
            }
            Auth::guard('web')->forgetUser();
        });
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
