<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Hub\Bags;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Bag;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\Trip;
use App\Modules\Hub\Trips;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\PermissionCatalogue;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Returns;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\RiderShift;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Support\Network;
use Tests\TestCase;

/** Riders, dispatch, hub and returns through the pages people use, and who may use them. */
class NetworkScreensTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private Branch $lahore;

    private Branch $karachi;

    private Rider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->tenant = $this->tenant();
        $this->rates($this->tenant);
        $this->owner = $this->owner($this->tenant);
        $this->lahore = $this->branch($this->tenant, 'LHE');
        $this->karachi = $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->rider = $this->rider($this->tenant, $this->lahore);
    }

    private function open(string $path)
    {
        return $this->call_('get', $this->url($this->tenant, $path));
    }

    private function send(string $path, array $data = [], string $method = 'post')
    {
        return $this->call_($method, $this->url($this->tenant, $path), $data);
    }

    private function code(Shipment $shipment): string
    {
        return $this->in($this->tenant, fn () => $shipment->pieces()->value('barcode'));
    }

    private function op(): string
    {
        return (string) Str::uuid();
    }

    /** A drawn signature as the page sends it. */
    private function drawing(): string
    {
        $image = imagecreatetruecolor(300, 120);
        imageline($image, 10, 60, 280, 40, (int) imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_each_role_reaches_exactly_the_pages_it_may_see(): void
    {
        $pages = [
            '/app/dispatch' => 'dispatch.view', '/app/dispatch/map' => 'dispatch.view', '/app/dispatch/positions' => 'dispatch.view', '/app/dispatch/settings' => 'dispatch.view', '/app/dispatch/zones/new' => 'dispatch.manage',
            '/app/runs' => 'dispatch.view', '/app/riders' => 'riders.view', '/app/riders/attendance' => 'riders.view', '/app/riders/new' => 'riders.manage', '/app/vehicles' => 'riders.view',
            '/app/hub/receive' => 'shipments.handle', '/app/hub/bags' => 'hub.view', '/app/hub/manifests' => 'hub.view', '/app/hub/trips' => 'hub.view', '/app/returns' => 'returns.view',
        ];

        foreach (PermissionCatalogue::defaultRoles() as $key => $role) {
            if ($role['audience'] !== 'staff') {
                continue;
            }

            $this->signIn($this->tenant, $this->staff($this->tenant, $key, $key));

            foreach ($pages as $path => $permission) {
                $allowed = $role['permissions'] === ['*'] || in_array($permission, $role['permissions'], true);
                $this->assertSame($allowed ? 200 : 403, $this->open($path)->getStatusCode(), "{$key} on {$path}");
            }
        }
    }

    public function test_a_day_from_the_board_to_the_signed_proof(): void
    {
        $merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $parcel = $this->ready($this->tenant, $this->lahore, ['merchant' => $merchant->ulid, 'payment_method' => 'account', 'cod_amount' => '900']);
        $this->signIn($this->tenant, $this->owner);
        $this->open('/app/dispatch')->assertOk()->assertSee($parcel->tracking_no)->assertSee('off duty');
        $this->send('/app/dispatch', ['date' => now('Asia/Karachi')->toDateString()])->assertSessionHas('error');
        $this->send('/app/dispatch', ['date' => now('Asia/Karachi')->toDateString(), 'rider' => [$parcel->ulid => $this->rider->ulid]])->assertSessionHas('status');
        $stop = $this->stopOf($this->tenant, $parcel);
        // While a rider has it, nobody is offered to move it by hand.
        $this->open("/app/shipments/{$parcel->ulid}")->assertOk()->assertSee('Bilal Rider')->assertDontSee('Next step')->assertDontSee('The receiver takes it here?');

        $this->signIn($this->tenant, $this->rider->user);
        $this->send('/rider/duty', ['to' => 'in', 'latitude' => '31.55', 'longitude' => '74.35'])->assertSessionHas('status');
        $this->open('/rider')->assertOk()->assertSee('1 delivery')->assertSee('On duty');
        $this->open("/rider/runs/{$stop->run->ulid}")->assertOk()->assertSee('Rafiq Receiver');
        $scan = fn (string $code) => $this->withHeader('Accept', 'application/json')->send("/rider/runs/{$stop->run->ulid}/scan", ['code' => $code]);
        $scan('NOTHING')->assertStatus(422)->assertJsonStructure(['message']);
        $scan($this->code($parcel))->assertOk()->assertJson(['code' => $this->code($parcel), 'left' => 0]);
        $this->flushHeaders();
        $this->send("/rider/runs/{$stop->run->ulid}/start")->assertSessionHas('status');
        $give = fn (array $data) => $this->send("/rider/stops/{$stop->ulid}/deliver", ['operation_id' => $this->op(), 'recipient' => 'Rafiq Receiver', 'relation' => 'family', ...$data]);
        $give(['recipient' => ''])->assertSessionHasErrors('recipient');
        $give(['collected' => '900', 'signature' => 'data:image/png;base64,bm90IGFuIGltYWdl'])->assertSessionHas('error');
        $give([])->assertSessionHas('error'); // the money is missing
        $give(['collected' => '900', 'signature' => $this->drawing(), 'photo' => UploadedFile::fake()->image('door.jpg', 60, 60), 'latitude' => '31.55', 'longitude' => '74.35'])->assertSessionHas('status');
        $this->assertSame('delivered', $this->in($this->tenant, fn () => $parcel->refresh()->status));

        $proof = $this->in($this->tenant, fn () => ProofOfDelivery::query()->firstOrFail());
        $this->open("/rider/stops/{$stop->ulid}")->assertOk()->assertSee("/rider/shipments/{$parcel->ulid}/proofs/{$proof->ulid}/signature");
        $files = fn (string $area) => ["{$area}/shipments/{$parcel->ulid}/proofs/{$proof->ulid}/signature", "{$area}/shipments/{$parcel->ulid}/proofs/{$proof->ulid}/photo"];

        foreach ($files('/rider') as $file) {
            $this->open($file)->assertOk();
        }

        // Another rider of the same branch sees nothing of it.
        $this->signIn($this->tenant, $this->rider($this->tenant, $this->lahore, 'Other Rider')->user);

        foreach (["/rider/runs/{$stop->run->ulid}", "/rider/stops/{$stop->ulid}", ...$files('/rider')] as $path) {
            $this->open($path)->assertNotFound();
        }

        $this->send("/rider/stops/{$stop->ulid}/deliver", ['operation_id' => $this->op(), 'recipient' => 'Me'])->assertNotFound();

        foreach ([[$this->owner, '/app'], [$this->portalUser($this->tenant, $merchant), '/merchant']] as [$who, $area]) {
            $this->signIn($this->tenant, $who);
            $this->open("{$area}/shipments/{$parcel->ulid}")->assertOk()->assertSee('Rafiq Receiver')->assertSee($files($area)[0]);

            foreach ($files($area) as $file) {
                $this->open($file)->assertOk();
            }

            $this->assertStringStartsWith('%PDF', (string) $this->open("{$area}/shipments/{$parcel->ulid}/proofs/{$proof->ulid}")->assertOk()->getContent());
        }

        $stranger = $this->portalUser($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Other shop']), name: 'Stranger');
        $this->signIn($this->tenant, $stranger);
        $this->open($files('/merchant')[0])->assertNotFound();
    }

    public function test_a_rider_works_with_a_code_and_records_what_went_wrong(): void
    {
        $this->signIn($this->tenant, $this->owner);
        $this->send('/app/dispatch/settings', ['max_attempts' => 1, 'max_stops' => 2, 'speed_kmh' => 25, 'stop_minutes' => 6, 'starts_at' => '09:00', 'needs_code' => 1], 'put')->assertSessionHas('status');
        [$one, $two, $three] = [$this->ready($this->tenant, $this->lahore), $this->ready($this->tenant, $this->lahore), $this->ready($this->tenant, $this->lahore)];
        $this->send('/app/dispatch', ['date' => now('Asia/Karachi')->toDateString(), 'pick' => [$one->ulid, $two->ulid, $three->ulid], 'all' => $this->rider->ulid])->assertSessionHas('error'); // two at most
        $run = $this->sendOut($this->tenant, $this->rider, $one, $two);
        $this->signIn($this->tenant, $this->rider->user);
        $stop = $this->stopOf($this->tenant, $one);
        $give = fn (string $code) => $this->send("/rider/stops/{$stop->ulid}/deliver", ['operation_id' => $this->op(), 'recipient' => 'R', 'code' => $code]);
        $give('')->assertSessionHas('error');
        $code = $this->in($this->tenant, fn () => app(DeliveryCodes::class)->issue($one->refresh()));
        $give($code === '000000' ? '111111' : '000000')->assertSessionHas('error');
        $give($code)->assertSessionHas('status');

        $other = $this->stopOf($this->tenant, $two);
        $fail = fn (array $data) => $this->send("/rider/stops/{$other->ulid}/fail", ['operation_id' => $this->op(), ...$data]);
        $fail(['reason' => ''])->assertSessionHasErrors('reason');
        $fail(['reason' => 'other_day'])->assertSessionHasErrors('wanted_date');
        $fail(['reason' => 'unavailable', 'note' => 'Shut'])->assertSessionHas('status');
        $this->send("/rider/runs/{$run->ulid}/finish")->assertSessionHas('error'); // the branch has not taken it back
        $this->scanIn($this->tenant, $this->lahore, $two);
        $this->send("/rider/runs/{$run->ulid}/finish")->assertSessionHas('status');
        $this->open('/rider/history')->assertOk()->assertSee($run->number);
        $this->signIn($this->tenant, $this->owner);
        $this->open("/app/runs/{$run->ulid}")->assertOk()->assertSee('Finished');
        $this->open("/app/stops/{$other->ulid}")->assertOk()->assertSee('Shut');
        $this->open('/app/reports/riders')->assertOk()->assertViewHas('rows', fn ($rows) => $rows->items()[0]['delivered'] === 1 && $rows->items()[0]['failed'] === 1);
    }

    /** Someone in Karachi, and then someone in another company, tries every address of Lahore. */
    public function test_nothing_of_another_branch_or_company_can_be_reached(): void
    {
        $merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        [$out, $back] = [$this->ready($this->tenant, $this->lahore), $this->ready($this->tenant, $this->lahore, ['merchant' => $merchant->ulid, 'payment_method' => 'account'])];
        $run = $this->sendOut($this->tenant, $this->rider, $out);
        $stop = $this->stopOf($this->tenant, $out);
        $second = $this->branch($this->tenant, 'ISB', 'Islamabad');
        [$bag, $manifest, $trip, $return, $vehicle, $zone, $shift] = $this->in($this->tenant, function () use ($second, $back) {
            $van = Vehicle::create(['registration' => 'LHE-1', 'type' => 'van', 'branch_id' => $this->lahore->id]);

            return [
                app(Bags::class)->start($this->owner, $this->lahore, $second, 'forward'), app(Manifests::class)->start($this->owner, $this->lahore, $second, 'forward'),
                app(Trips::class)->plan($this->owner, $van, [['branch' => $this->lahore->id, 'at' => null], ['branch' => $second->id, 'at' => null]], ['driver_name' => 'D']),
                app(Returns::class)->ask($this->owner, $back->refresh(), ['kind' => 'origin', 'reason' => 'merchant']), $van,
                Zone::create(['name' => 'North', 'branch_id' => $this->lahore->id, 'cities' => ['Lahore'], 'postal_codes' => []]),
                app(RiderManager::class)->plan($this->rider, now()->addDay(), now()->addDay()->addHours(8)),
            ];
        });
        $this->in($this->tenant, fn () => $this->rider->forceFill(['last_latitude' => '31.5', 'last_longitude' => '74.3', 'last_seen_at' => now()])->save());
        $body = ['operation_id' => $this->op(), 'recipient' => 'X', 'reason' => 'unavailable', 'code' => 'X', 'parcels' => 1, 'seal' => 'S', 'decision' => 'authorise', 'to' => 'in', 'active' => 0, 'from' => 'x', 'now' => 1];
        $addresses = [
            ['get', "runs/{$run->ulid}"], ['post', "runs/{$run->ulid}/finish"], ['post', "runs/{$run->ulid}/start"], ['post', "runs/{$run->ulid}/scan"], ['post', "runs/{$run->ulid}/order"],
            ['get', "stops/{$stop->ulid}"], ['delete', "stops/{$stop->ulid}"], ['post', "stops/{$stop->ulid}/deliver"], ['post', "stops/{$stop->ulid}/fail"], ['post', "stops/{$stop->ulid}/collect"], ['post', "stops/{$stop->ulid}/collect-unbooked"], ['post', "stops/{$stop->ulid}/code"],
            ['get', "riders/{$this->rider->ulid}"], ['get', "riders/{$this->rider->ulid}/edit"], ['put', "riders/{$this->rider->ulid}"], ['put', "riders/{$this->rider->ulid}/active"], ['post', "riders/{$this->rider->ulid}/invite"], ['post', "riders/{$this->rider->ulid}/shifts"], ['delete', "riders/{$this->rider->ulid}/shifts/{$shift->ulid}"], ['post', "riders/{$this->rider->ulid}/duty"],
            ['put', "vehicles/{$vehicle->ulid}"], ['get', "dispatch/zones/{$zone->ulid}"], ['put', "dispatch/zones/{$zone->ulid}"],
            ['get', "hub/bags/{$bag->ulid}"], ['post', "hub/bags/{$bag->ulid}/scan"], ['post', "hub/bags/{$bag->ulid}/seal"], ['post', "hub/bags/{$bag->ulid}/reopen"], ['post', "hub/bags/{$bag->ulid}/empty"], ['delete', "hub/bags/{$bag->ulid}/items/1"],
            ['get', "hub/manifests/{$manifest->ulid}"], ['get', "hub/manifests/{$manifest->ulid}/print"], ['post', "hub/manifests/{$manifest->ulid}/scan"], ['post', "hub/manifests/{$manifest->ulid}/dispatch"], ['post', "hub/manifests/{$manifest->ulid}/receive"], ['post', "hub/manifests/{$manifest->ulid}/finish"], ['post', "hub/manifests/{$manifest->ulid}/items/1"], ['get', "hub/manifests/{$manifest->ulid}/items/1/photo"], ['delete', "hub/manifests/{$manifest->ulid}/items/1"], ['delete', "hub/manifests/{$manifest->ulid}"],
            ['get', "hub/trips/{$trip->ulid}"], ['post', "hub/trips/{$trip->ulid}/cancel"], ['post', "hub/trips/{$trip->ulid}/stops/{$this->in($this->tenant, fn () => $trip->stops()->value('id'))}/depart"],
            ['get', "returns/{$return->ulid}"], ['post', "returns/{$return->ulid}/decide"], ['post', "returns/{$return->ulid}/hand-over"],
            ['get', "shipments/{$out->ulid}/hand-over"], ['post', "shipments/{$out->ulid}/hand-over"], ['post', "shipments/{$out->ulid}/code"], ['post', "shipments/{$out->ulid}/returns"],
        ];

        $manager = $this->staff($this->tenant, 'branch_manager', 'Karachi Manager');
        $this->assign($this->tenant, $manager, [$this->karachi->ulid => 'branch']);
        $this->signIn($this->tenant, $manager);

        foreach ($addresses as [$method, $path]) {
            $this->send("/app/{$path}", $body, $method)->assertNotFound();
        }

        foreach (['/app/dispatch', '/app/runs', '/app/riders', '/app/riders/attendance', '/app/vehicles', '/app/hub/bags', '/app/hub/manifests', '/app/hub/trips', '/app/returns?view=all', '/app/dispatch/settings', '/app/reports/riders', '/app/reports/hubs'] as $list) {
            $page = $this->open($list)->getContent();

            foreach ([$run->number, 'Bilal Rider', $bag->number, $manifest->number, $trip->number, $return->number, 'LHE-1', '>North<'] as $text) {
                $this->assertStringNotContainsString($text, (string) $page, "{$text} on {$list}");
            }
        }

        $this->open('/app/dispatch/positions')->assertOk()->assertJsonCount(0, 'riders');
        $this->withHeader('Accept', 'application/json')->send('/app/hub/receive', ['branch' => $this->lahore->ulid, 'code' => $this->code($out)])->assertStatus(422);
        $this->flushHeaders();
        // A parcel or rider of Lahore cannot be named in a form either.
        $this->send('/app/dispatch', ['date' => now('Asia/Karachi')->toDateString(), 'rider' => [$out->ulid => $this->rider->ulid]])->assertSessionHas('error');
        $this->send('/app/hub/bags', ['from' => $this->lahore->ulid, 'to' => $this->karachi->ulid, 'kind' => 'forward'])->assertSessionHas('error');

        $other = $this->tenant('beta');
        $this->signIn($other, $this->owner($other));

        foreach ($addresses as [$method, $path]) {
            $this->call_($method, $this->url($other, "/app/{$path}"), $body)->assertNotFound();
        }

        // The rider's own area does not open the office, nor the other way round.
        $this->signIn($this->tenant, $this->rider->user);
        $this->assertContains($this->open('/app/dispatch')->getStatusCode(), [302, 403]);
        $this->signIn($this->tenant, $this->owner);
        $this->assertContains($this->open('/rider')->getStatusCode(), [302, 403]);
    }

    public function test_riders_vehicles_shifts_and_areas_are_managed_on_their_pages(): void
    {
        $this->signIn($this->tenant, $this->owner);
        $this->send('/app/vehicles', ['registration' => 'lhe-22', 'type' => 'van', 'branch' => $this->lahore->ulid, 'capacity_kg' => '300'])->assertSessionHas('status');
        $van = $this->in($this->tenant, fn () => Vehicle::query()->where('registration', 'LHE-22')->firstOrFail());
        $area = ['name' => 'Centre', 'branch' => $this->lahore->ulid];
        $this->send('/app/dispatch/zones', $area)->assertSessionHas('error');
        $this->send('/app/dispatch/zones', [...$area, 'polygon' => '[[1,2],[3,400],[5,6]]'])->assertSessionHasErrors('polygon.1.1');
        $this->send('/app/dispatch/zones', [...$area, 'cities' => "Lahore\nKasur", 'postal_codes' => '54000, 54*'])->assertSessionHas('status');
        $zone = $this->in($this->tenant, fn () => Zone::query()->firstOrFail());
        $this->assertSame([['Lahore', 'Kasur'], ['54000', '54*']], [$zone->cities, $zone->postal_codes]);
        $person = ['name' => 'Rehana Rider', 'email' => 'Rehana@Riders.example', 'phone' => '+92 300 1', 'branch' => $this->lahore->ulid, 'vehicle' => $van->ulid, 'work' => ['deliveries'], 'zones' => [$zone->ulid]];
        $this->send('/app/riders', [...$person, 'work' => []])->assertSessionHasErrors('work');
        $this->send('/app/riders', $person)->assertSessionHas('status');
        $rider = $this->in($this->tenant, fn () => Rider::query()->with('user')->latest('id')->firstOrFail());
        $this->assertSame('rehana@riders.example', $rider->user->email);
        $this->open("/app/riders/{$rider->ulid}")->assertOk()->assertSee('LHE-22')->assertSee('Centre');

        // Five days of shifts are planned, of which two are Tuesdays or Thursdays.
        $this->travelTo('2026-06-01 06:00:00');
        $this->signIn($this->tenant, $this->owner);
        $this->send("/app/riders/{$rider->ulid}/shifts", ['from' => '2026-06-01', 'until' => '2026-06-05', 'start' => '22:00', 'end' => '06:00', 'days' => [2, 4]])->assertSessionHas('status', '2 shifts planned.');
        $shifts = $this->in($this->tenant, fn () => RiderShift::query()->where('rider_id', $rider->id)->orderBy('starts_at')->get());
        $this->assertSame([8, 8], $shifts->map(fn ($s) => (int) $s->starts_at->diffInHours($s->ends_at))->all());
        $this->send("/app/riders/{$rider->ulid}/shifts/{$shifts[1]->ulid}", [], 'delete')->assertSessionHas('status');
        // On duty today, although the next shift is already planned.
        $this->send("/app/riders/{$rider->ulid}/duty", ['to' => 'in'])->assertSessionHas('status');
        $this->assertSame('available', $this->in($this->tenant, fn () => Rider::query()->with('duty')->findOrFail($rider->id)->availability()));
        $this->open('/app/riders/attendance?date=2026-06-01')->assertOk()->assertSee('Rehana Rider');
        $this->open('/app/riders/attendance?date=2026-06-04')->assertOk()->assertDontSee('Rehana Rider');
        $this->in($this->tenant, fn () => $rider->user->forceFill(['password' => self::PASSWORD])->save());
        $this->send("/app/riders/{$rider->ulid}/active", ['active' => 0], 'put')->assertSessionHas('status');
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->post($this->url($this->tenant, '/rider/login'), ['email' => $rider->user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');
    }

    public function test_a_van_goes_from_one_branch_to_the_other_on_the_hub_pages(): void
    {
        [$one, $two] = array_map(fn () => $this->book($this->tenant, $this->lahore, ['destination_branch' => $this->karachi->ulid, 'payment_method' => 'receiver_pays']), [1, 2]);
        $van = $this->in($this->tenant, fn () => Vehicle::create(['registration' => 'LHE-9', 'type' => 'van', 'branch_id' => $this->lahore->id]));
        $this->signIn($this->tenant, $this->owner);

        foreach ([$one, $two] as $parcel) {
            $this->withHeader('Accept', 'application/json')->send('/app/hub/receive', ['branch' => $this->lahore->ulid, 'code' => $this->code($parcel)])->assertOk()->assertJson(['tone' => 'good']);
        }

        $this->flushHeaders();
        $route = ['from' => $this->lahore->ulid, 'to' => $this->karachi->ulid, 'kind' => 'forward'];
        $this->send('/app/hub/bags', $route)->assertRedirect();
        $bag = $this->in($this->tenant, fn () => Bag::query()->firstOrFail());
        $this->send("/app/hub/bags/{$bag->ulid}/scan", ['code' => $this->code($one)])->assertSessionHas('status');
        $this->send("/app/hub/bags/{$bag->ulid}/seal", ['seal' => 's-77'])->assertSessionHas('status');
        $this->open("/app/hub/bags/{$bag->ulid}")->assertOk()->assertSee('S-77')->assertSee($one->tracking_no);
        $this->send('/app/hub/manifests', $route)->assertRedirect();
        $manifest = $this->in($this->tenant, fn () => Manifest::query()->firstOrFail());
        $url = "/app/hub/manifests/{$manifest->ulid}";

        foreach ([$bag->number, $this->code($two)] as $code) {
            $this->send("{$url}/scan", ['code' => $code])->assertSessionHas('status');
        }

        $this->send("{$url}/dispatch", ['now' => 1])->assertSessionHasErrors('vehicle');
        $this->send("{$url}/dispatch", ['now' => 1, 'vehicle' => $van->ulid, 'driver_name' => 'Dost'])->assertSessionHas('status');
        $this->open("{$url}/print")->assertOk()->assertSee('LHE-9')->assertSee('S-77');
        $this->open("/app/shipments/{$two->ulid}")->assertOk()->assertSee($manifest->number)->assertDontSee('Next step');
        $trip = $this->in($this->tenant, fn () => Trip::query()->firstOrFail());
        $this->open("/app/hub/trips/{$trip->ulid}")->assertOk()->assertSee('Dost');

        // Karachi counts, one parcel is not there, and only a person with that right settles it.
        $sorter = $this->staff($this->tenant, 'sorting_officer', 'Sana Sorter');
        $this->assign($this->tenant, $sorter, [$this->karachi->ulid => 'branch']);
        $this->signIn($this->tenant, $sorter);
        $this->send("{$url}/receive", ['code' => $bag->number])->assertSessionHas('status');
        $this->send("{$url}/finish")->assertSessionHas('error');
        $item = $this->in($this->tenant, fn () => $manifest->items()->where('result', 'missing')->firstOrFail());
        $this->send("{$url}/items/{$item->id}", ['how' => 'lost', 'note' => 'x'])->assertForbidden();
        $this->signIn($this->tenant, $this->owner);
        $this->open($url)->assertOk()->assertSee('Missing');
        $this->send("{$url}/items/{$item->id}", ['how' => 'lost', 'note' => 'Not in the van'])->assertSessionHas('status');
        $this->assertSame(['closed', 'lost'], $this->in($this->tenant, fn () => [$manifest->refresh()->status, $two->refresh()->status]));
        $this->open('/app/reports/hubs')->assertOk()->assertSee('KHI');
    }

    public function test_a_merchant_asks_for_a_return_and_confirms_it(): void
    {
        $merchant = $this->merchant($this->tenant, ['billing_type' => 'account']);
        $parcel = $this->ready($this->tenant, $this->lahore, ['merchant' => $merchant->ulid, 'payment_method' => 'account']);
        $agent = $this->staff($this->tenant, 'support_agent', 'Sami Support');
        $this->signIn($this->tenant, $agent);
        $this->send("/app/shipments/{$parcel->ulid}/returns", ['kind' => 'origin', 'reason' => 'merchant'])->assertRedirect();
        $return = $this->in($this->tenant, fn () => ShipmentReturn::query()->firstOrFail());
        $this->assertSame('requested', $return->status);
        $this->send("/app/returns/{$return->ulid}/decide", ['decision' => 'authorise'])->assertForbidden();
        $this->signIn($this->tenant, $this->owner);
        $this->open('/app/returns')->assertOk()->assertSee($return->number);
        $this->send("/app/returns/{$return->ulid}/decide", ['decision' => 'decline'])->assertSessionHasErrors('note');
        $this->send("/app/returns/{$return->ulid}/decide", ['decision' => 'authorise', 'charge' => '50'])->assertSessionHas('status');
        $this->send("/app/returns/{$return->ulid}/hand-over", ['operation_id' => $this->op(), 'recipient' => 'Shop desk'])->assertSessionHas('status');

        $user = $this->portalUser($this->tenant, $merchant);
        $this->signIn($this->tenant, $this->portalUser($this->tenant, $this->merchant($this->tenant, ['business_name' => 'Other']), name: 'Stranger'));
        $this->open('/merchant/returns')->assertOk()->assertDontSee($return->number);
        $this->send("/merchant/returns/{$return->ulid}", ['answer' => 'confirmed'])->assertNotFound();
        $this->signIn($this->tenant, $user);
        $this->open('/merchant/returns')->assertOk()->assertSee($return->number);
        $this->send("/merchant/returns/{$return->ulid}", ['answer' => 'problem'])->assertSessionHasErrors('note');
        $this->send("/merchant/returns/{$return->ulid}", ['answer' => 'confirmed'])->assertSessionHas('status');
        $this->send("/merchant/returns/{$return->ulid}", ['answer' => 'problem', 'note' => 'Late thought'])->assertSessionHas('error');
        $this->open('/merchant/reports/returns')->assertOk()->assertSee($parcel->tracking_no);
    }

    public function test_work_goes_on_when_the_live_server_is_down(): void
    {
        $parcel = $this->ready($this->tenant, $this->lahore);
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => '1', 'options' => ['host' => '127.0.0.1', 'port' => 9, 'scheme' => 'http', 'useTLS' => false], 'client_options' => config('broadcasting.connections.reverb.client_options')]]);
        $this->signIn($this->tenant, $this->owner);
        $this->send('/app/dispatch', ['date' => now('Asia/Karachi')->toDateString(), 'rider' => [$parcel->ulid => $this->rider->ulid]])->assertSessionHas('status');
        $this->assertSame('assigned', $this->stopOf($this->tenant, $parcel)->status);
        $this->assertSame(1, config('broadcasting.connections.reverb.client_options.connect_timeout'));
    }

    public function test_the_dashboard_and_the_map_show_the_day(): void
    {
        [$one, $two] = [$this->ready($this->tenant, $this->lahore), $this->ready($this->tenant, $this->lahore)];
        $this->in($this->tenant, fn () => app(RiderManager::class)->checkIn($this->rider, ['31.5', '74.3']));
        $run = $this->sendOut($this->tenant, $this->rider, $one, $two);
        $this->handOver($this->tenant, $one);
        $this->signIn($this->tenant, $this->owner);
        $this->open('/app')->assertOk()->assertSee('Bilal Rider');
        $this->open('/app/dispatch/positions')->assertOk()->assertJsonPath('riders.0.name', 'Bilal Rider')->assertJsonPath('riders.0.progress', [1, 2])->assertJsonPath('riders.0.state', 'available');
        $this->open('/app/dispatch/map')->assertOk();
        $this->assertSame(1, $this->in($this->tenant, fn () => RunStop::query()->where('run_id', $run->id)->where('status', 'loaded')->count()));
    }
}
