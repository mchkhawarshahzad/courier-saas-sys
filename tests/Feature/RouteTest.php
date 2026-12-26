<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Planner;
use App\Modules\Dispatch\Routes;
use App\Modules\Messaging\MessageMail;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Network;
use Tests\TestCase;

/** Positions lie on a line to the north: a hundredth of a degree is 1.112 km, 1.446 km with the detour, 3.47 minutes at 25 km/h. */
class RouteTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $t;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-02 08:00', 'Asia/Karachi')->utc());
        $this->platformReady();
        $this->t = $this->tenant();
        $this->rates($this->t);
        $this->branch = $this->branch($this->t, 'LHE');
        $this->in($this->t, fn () => $this->branch->update(['latitude' => 31.5, 'longitude' => 74.3]));
        Mail::fake();
    }

    private function parcel(string $name, ?float $north, array $values = []): Shipment
    {
        $s = $this->ready($this->t, $this->branch, ['receiver' => ['name' => $name, 'phone' => '+92 300 5550101', 'email' => strtolower($name).'@x.example', 'line1' => "{$name} street", 'city' => 'Lahore', 'country' => 'PK']]);
        $this->in($this->t, fn () => $s->update(['receiver_latitude' => $north === null ? null : 31.5 + $north / 100, 'receiver_longitude' => $north === null ? null : 74.3, 'expected_delivery_at' => now()->addDays(3), ...$values]));

        return $s;
    }

    /** @return array<string, string> name => arrival, in the order of the run */
    private function times(Run $run): array
    {
        return $this->in($this->t, fn () => $run->stops()->with('shipment')->whereIn('status', ['assigned', 'loaded'])->get()->mapWithKeys(fn (RunStop $s) => [$s->shipment->receiver_name => $s->arrives_at?->copy()->setTimezone('Asia/Karachi')->format('H:i')])->all());
    }

    public function test_assigning_plans_the_way_with_arrival_times(): void
    {
        $rider = $this->rider($this->t, $this->branch);
        $run = $this->assignTo($this->t, $rider, $this->parcel('Far', 6), $this->parcel('Near', 2), $this->parcel('Middle', 4), $this->parcel('Nowhere', null));
        // Start at 9:00; 6.9 minutes between doors, 6 at each, and 10 to the one that is not on the map.
        $times = $this->times($run);
        $this->assertSame(['Near' => '09:06', 'Middle' => '09:19', 'Far' => '09:32'], array_diff_key($times, ['Nowhere' => 1]));
        $run = $this->in($this->t, fn () => $run->refresh());
        $this->assertSame(['8.67', 'straight', 1], [(string) $run->route_km, $run->route_source, $run->route_unknown]);
        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, "/app/runs/{$run->ulid}"))->assertOk()->assertSee('8.7 km')->assertSee('not along roads')->assertSee('position of 1 address is not known')->assertSee('09:19')->assertSee('data-way-map', false);

        // By hand the order may be anything, and the times follow.
        $this->in($this->t, fn () => app(Dispatcher::class)->reorder($this->owner($this->t), $run, $run->stops()->pluck('ulid')->reverse()->values()->all()));
        $this->assertNotSame($times, $this->times($run));
        $this->post($this->url($this->t, "/app/runs/{$run->ulid}/order"), ['nearest' => 1])->assertSessionHas('status', fn ($s) => str_contains($s, 'saves about'));
        $this->assertSame($times, $this->times($run));
        $this->post($this->url($this->t, "/app/runs/{$run->ulid}/order"), ['nearest' => 1])->assertSessionHas('status', 'No shorter order was found than this one.');
    }

    public function test_windows_are_kept_and_the_ones_that_cannot_be_are_named(): void
    {
        $rider = $this->rider($this->t, $this->branch);
        $run = $this->assignTo($this->t, $rider, $this->parcel('Near', 2), $this->parcel('Early', 10, ['delivery_window' => '09:00-12:00']), $this->parcel('Late', 3, ['delivery_window' => '12:00-15:00']));
        $times = $this->times($run);
        $this->assertSame('Late', array_key_last($times));
        $this->assertSame('12:00', $times['Late']);
        $this->assertLessThan('12:00', $times['Early']);

        $far = $this->assignTo($this->t, $this->rider($this->t, $this->branch, 'Second'), $this->parcel('Remote', 120, ['delivery_window' => '09:00-12:00']));
        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, "/app/runs/{$far->ulid}"))->assertSee('too late, wanted by 12:00');
        $this->post($this->url($this->t, "/app/runs/{$far->ulid}/order"), ['nearest' => 1])->assertSessionHas('status', fn ($s) => str_contains($s, '1 stop cannot be reached in time.'));
    }

    public function test_times_follow_the_work_and_one_warning_comes_before_it_is_late(): void
    {
        $rider = $this->rider($this->t, $this->branch);
        [$near, $end] = [$this->parcel('Near', 2), $this->parcel('End', 6, ['delivery_window' => '09:00-12:00'])];
        $this->travelTo(Carbon::parse('2027-03-02 10:30', 'Asia/Karachi')->utc());
        $run = $this->sendOut($this->t, $rider, $near, $end);
        $this->artisan('routes:watch');
        $this->assertSame(['Near' => '10:36', 'End' => '10:56'], $this->times($run));
        $this->get($this->url($this->t, '/track?n='.$end->tracking_no))->assertOk()->assertSee('10:30–11:30');

        $late = fn () => $this->in($this->t, fn () => Happening::query()->where('kind', 'shipment.late')->count());
        $this->travelTo(Carbon::parse('2027-03-02 11:30', 'Asia/Karachi')->utc());
        $this->artisan('routes:watch');
        $this->assertSame(['Near' => '11:36', 'End' => '11:56'], $this->times($run));
        $this->assertSame(0, $late());

        // Ten more minutes at the first door, and the second is not reached by twelve any more.
        $this->travelTo(Carbon::parse('2027-03-02 11:40', 'Asia/Karachi')->utc());
        $this->artisan('routes:watch');
        $this->artisan('routes:watch');
        $this->assertSame(1, $late());
        Mail::assertSent(MessageMail::class, fn (MessageMail $m) => $m->hasTo('end@x.example') && str_contains($m->render(), '12:06'));
        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, '/app/dispatch'))->assertSee('Will be late')->assertSee('12:06');

        // The first delivery is recorded: the way is counted from there.
        $this->handOver($this->t, $near);
        $this->assertSame(['End' => '11:53'], $this->times($run));
        $this->get($this->url($this->t, '/app/dispatch'))->assertDontSee('Will be late');
        $this->travelTo(Carbon::parse('2027-03-02 12:30', 'Asia/Karachi')->utc());
        $this->artisan('routes:watch');
        $this->assertSame(1, $late(), 'It was said once.');
        $this->handOver($this->t, $end);
        $this->assertNull($this->in($this->t, fn () => $run->refresh())->route_km);
    }

    public function test_a_routing_server_gives_roads_and_its_failure_is_said(): void
    {
        $rider = $this->rider($this->t, $this->branch);
        $this->signIn($this->t, $this->owner($this->t));
        $settings = ['needs_signature' => 0, 'needs_photo' => 0, 'needs_code' => 0, 'needs_position' => 0, 'max_attempts' => 3, 'max_stops' => 60, 'speed_kmh' => 30, 'stop_minutes' => 4, 'starts_at' => '10:00'];
        $save = fn (string $url) => $this->from($this->url($this->t, '/app/dispatch/settings'))->put($this->url($this->t, '/app/dispatch/settings'), [...$settings, 'router_url' => $url]);
        $save('https://127.0.0.1')->assertSessionHas('error');
        $save('http://93.184.216.34')->assertSessionHas('error');
        $save('https://93.184.216.34')->assertSessionHasNoErrors()->assertSessionMissing('error');
        // By road the one that looks near is far away.
        Http::fake(['https://93.184.216.34/table/*' => Http::response(['code' => 'Ok', 'durations' => [[0, 1200, 300], [1200, 0, 900], [300, 900, 0]], 'distances' => [[0, 20000, 5000], [20000, 0, 15000], [5000, 15000, 0]]])]);
        $run = $this->assignTo($this->t, $rider, $this->parcel('Near', 2), $this->parcel('Far', 6));
        $this->assertSame(['Far' => '10:05', 'Near' => '10:24'], $this->times($run));
        $run = $this->in($this->t, fn () => $run->refresh());
        $this->assertSame(['20.00', 'road', null], [(string) $run->route_km, $run->route_source, $run->route_problem]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '74.3') && ! str_contains($r->url(), 'Near'));

        Http::swap(new Factory);
        Http::fake(['*' => Http::response('no', 500)]);
        $this->in($this->t, fn () => app(Routes::class)->plan($run));
        $this->assertSame('straight', $this->in($this->t, fn () => $run->refresh())->route_source);
        $this->get($this->url($this->t, "/app/runs/{$run->ulid}"))->assertSee('The routing server');
    }

    public function test_the_proposal_leaves_time_for_each_window_and_says_why(): void
    {
        $rider = $this->rider($this->t, $this->branch);
        $this->in($this->t, function () use ($rider) {
            DeliverySettings::current()->update(['stop_minutes' => 54]);
            app(RiderManager::class)->checkIn($rider);
        });
        // An hour for each stop: three fit between nine and twelve.
        $parcels = collect(range(1, 5))->map(fn ($i) => $this->parcel("P{$i}", $i, ['delivery_window' => $i === 5 ? null : '09:00-12:00']));
        $plan = $this->in($this->t, fn () => app(Planner::class)->propose($parcels->map->refresh(), '2027-03-02', 'delivery'));
        $this->assertSame(['goes anywhere, no stops yet', 'goes anywhere, 1 stop so far', 'goes anywhere, 2 stops so far'], [$plan[$parcels[0]->id]['why'], $plan[$parcels[1]->id]['why'], $plan[$parcels[2]->id]['why']]);
        $this->assertSame([null, 'Nobody has time left between 09:00-12:00'], [$plan[$parcels[3]->id]['rider'], $plan[$parcels[3]->id]['reason']]);
        $this->assertNotNull($plan[$parcels[4]->id]['rider']);
        $this->signIn($this->t, $this->owner($this->t));
        $this->get($this->url($this->t, '/app/dispatch?propose=1'))->assertSee('goes anywhere, 1 stop so far')->assertSee('Nobody has time left');
    }
}
