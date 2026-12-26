<?php

namespace Tests\Feature;

use App\Modules\Billing\Models\PlanFeature;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\DeliveryRecorder;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Dispatch\Planner;
use App\Modules\Dispatch\RunWork;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Network;
use Tests\TestCase;

class DispatchTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->a = $this->tenant('alpha');
        $this->rates($this->a);
    }

    public function test_a_parcel_goes_out_with_a_rider_and_is_delivered_with_proof(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        $shipment = $this->ready($this->a, $lhe, ['payment_method' => 'sender_cash', 'cod_amount' => '1500']);
        $this->assertSame('received_origin', $shipment->status);
        $run = $this->sendOut($this->a, $rider, $shipment);
        $this->assertSame('out_for_delivery', $shipment->refresh()->status);
        $this->refused('no result yet', $this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        $this->refused('The amount to pay is PKR 1,500.00', $this->a, fn () => $this->handOver($this->a, $shipment));
        $this->refused('name of the person', $this->a, fn () => $this->handOver($this->a, $shipment, ['recipient' => ' ', 'collected' => '1500']));

        $data = ['operation_id' => (string) Str::uuid(), 'collected' => '1500', 'position' => ['31.5204000', '74.3587000']];
        $first = $this->handOver($this->a, $shipment, $data);
        $this->assertTrue($first->is($this->handOver($this->a, $shipment, $data)));
        $this->in($this->a, function () use ($shipment, $rider, $run) {
            $this->assertSame('delivered', $shipment->refresh()->status);
            $proof = ProofOfDelivery::query()->sole();
            $this->assertSame(['Rafiq Receiver', '1500.0000', '1500.0000', 1, 1, $rider->user->name], [$proof->recipient, (string) $proof->amount_due, (string) $proof->amount_collected, $proof->pieces, $proof->pieces_total, $proof->delivered_by]);
            $this->assertNotNull($rider->refresh()->last_seen_at);
            app(Dispatcher::class)->finish($rider->user, $run);
            $this->assertSame('finished', $run->refresh()->status);
        });
        $this->assertChain($this->a, $shipment);
    }

    public function test_required_proof_is_enforced_on_every_path(): void
    {
        Storage::fake('private');
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        [$one, $two] = [$this->ready($this->a, $lhe), $this->ready($this->a, $lhe)];
        $this->in($this->a, fn () => DeliverySettings::current()->update(['needs_signature' => true, 'needs_code' => true, 'needs_position' => true]));
        $this->sendOut($this->a, $rider, $one);
        $sign = ['signature' => UploadedFile::fake()->image('s.png', 300, 100)];
        $this->refused('sign', $this->a, fn () => $this->handOver($this->a, $one));
        $this->refused('delivery code', $this->a, fn () => $this->handOver($this->a, $one, $sign));
        $this->refused('position', $this->a, fn () => $this->handOver($this->a, $one, [...$sign, 'code' => '123456']));
        $all = [...$sign, 'position' => ['31.5', '74.3']];

        // Staff cannot go round it, neither with the recorder nor with a bare status.
        $owner = $this->owner($this->a);
        $this->in($this->a, fn () => app(StatusMachine::class)->move($two, 'out_for_delivery', $owner, ['operation_id' => (string) Str::uuid()]));
        $this->refused('sign', $this->a, fn () => app(DeliveryRecorder::class)->deliver($two, $owner, ['operation_id' => (string) Str::uuid(), 'recipient' => 'X']));

        // Five wrong codes end the code, although each try fails.
        $code = $this->in($this->a, fn () => app(DeliveryCodes::class)->issue($one));
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 4; $i >= 0; $i--) {
            $this->refused("Tries left: {$i}", $this->a, fn () => $this->handOver($this->a, $one, [...$all, 'code' => $wrong]));
        }

        $this->refused('no valid code', $this->a, fn () => $this->handOver($this->a, $one, [...$all, 'code' => $code]));
        $code = $this->in($this->a, fn () => app(DeliveryCodes::class)->issue($one));
        $proof = $this->handOver($this->a, $one, [...$all, 'code' => $code]);
        $this->assertNotNull($proof->code_verified_at);
        $this->assertNotNull($proof->signature_file_id);
    }

    public function test_attempts_are_repeated_and_then_fail(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        $shipment = $this->ready($this->a, $lhe);

        foreach (['delivery_attempted', 'delivery_attempted', 'delivery_failed'] as $i => $status) {
            $run = $this->sendOut($this->a, $rider, $shipment);
            $this->fails($this->a, $shipment, 'unavailable');
            $this->assertSame($status, $shipment->refresh()->status, "attempt {$i}");
            $this->refused('Still with the rider', $this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
            $this->scanIn($this->a, $lhe, $shipment);
            $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        }

        $this->assertSame($lhe->id, $shipment->refresh()->current_branch_id);
        $this->assertSame(3, $this->in($this->a, fn () => DeliveryAttempt::query()->where('shipment_id', $shipment->id)->count()));
        $this->assertChain($this->a, $shipment);
    }

    public function test_another_day_is_kept_and_a_parcel_can_come_back_unvisited(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        [$one, $two] = [$this->ready($this->a, $lhe), $this->ready($this->a, $lhe)];
        $run = $this->sendOut($this->a, $rider, $one, $two);
        $this->refused('Choose the day', $this->a, fn () => $this->fails($this->a, $one, 'other_day'));
        $this->fails($this->a, $one, 'other_day', ['wanted_date' => now('Asia/Karachi')->addDays(2)->toDateString()]);
        $this->assertSame(now('Asia/Karachi')->addDays(2)->toDateString(), $one->refresh()->delivery_date->toDateString());
        $this->scanIn($this->a, $lhe, $one);
        $this->scanIn($this->a, $lhe, $two);
        $this->assertSame('received_destination', $two->refresh()->status);
        $this->assertSame('dropped', $this->stopOf($this->a, $two)->status);
        $this->assertSame(1, $this->in($this->a, fn () => DeliveryAttempt::query()->count()));
        $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        $this->assertChain($this->a, $two);
    }

    public function test_the_receiver_may_take_only_some_pieces(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        $shipment = $this->ready($this->a, $lhe, ['cod_amount' => '900', 'pieces' => [['weight' => '1'], ['weight' => '2'], ['weight' => '3']]]);
        $codes = $this->in($this->a, fn () => $shipment->pieces()->pluck('barcode')->all());
        $run = $this->sendOut($this->a, $rider, $shipment);
        $this->refused('More than', $this->a, fn () => $this->handOver($this->a, $shipment, ['pieces' => [$codes[0]], 'collected' => '901']));
        $this->handOver($this->a, $shipment, ['pieces' => [$codes[0], $codes[2]], 'collected' => '600']);
        $this->in($this->a, function () use ($shipment, $codes, $rider, $run) {
            $child = Shipment::query()->where('parent_id', $shipment->id)->sole();
            $this->assertSame([$shipment->tracking_no.'-R1', 'delivery_failed', 1, '0.0000', '0.0000'], [$child->tracking_no, $child->status, $child->piece_count, (string) $child->total_amount, (string) $child->cod_amount]);
            $this->assertSame(['delivered', 2], [$shipment->refresh()->status, $shipment->piece_count]);
            $this->assertSame([$codes[1]], $child->pieces()->pluck('barcode')->all());
            $this->assertSame(['part', 'requested'], ShipmentReturn::query()->sole()->only(['kind', 'status']) === [] ? [] : array_values(ShipmentReturn::query()->sole()->only(['kind', 'status'])));
            $this->refused('Still with the rider', $this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        });
        $child = $this->in($this->a, fn () => Shipment::query()->where('parent_id', $shipment->id)->sole());
        $this->scanIn($this->a, $lhe, $child);
        $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        $this->assertChain($this->a, $shipment);
        $this->assertChain($this->a, $child);
    }

    public function test_parcels_are_collected_from_the_sender(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $rider = $this->rider($this->a, $lhe);
        $shop = $this->merchant($this->a);
        [$one, $two] = [$this->book($this->a, $lhe, ['merchant' => $shop->ulid, 'pieces' => [['weight' => '1'], ['weight' => '2']]]), $this->book($this->a, $lhe, ['merchant' => $shop->ulid])];
        $stranger = $this->book($this->a, $lhe);
        $run = $this->assignTo($this->a, $rider, $one);
        $this->assertSame('pickup_assigned', $one->refresh()->status);
        $this->in($this->a, function () use ($rider, $run, $one, $two, $stranger) {
            $work = app(RunWork::class);
            $stop = $run->stops()->sole();
            $codes = $one->pieces()->pluck('barcode');
            $this->refused('Start the run', $this->a, fn () => $work->collect($rider->user, $stop, $codes[0]));
            app(Dispatcher::class)->start($rider->user, $run);
            $work->collect($rider->user, $stop, $codes[0]);
            $this->assertSame('pickup_assigned', $one->refresh()->status);
            $this->refused('already scanned', $this->a, fn () => $work->collect($rider->user, $stop, $codes[0]));
            $this->refused('does not belong', $this->a, fn () => $work->collect($rider->user, $stop, $stranger->pieces()->value('barcode')));
            // The shop hands over one more parcel than planned.
            $work->collect($rider->user, $stop, $two->pieces()->value('barcode'));
            $work->collect($rider->user, $stop, $codes[1]);
        });
        $this->assertSame(['picked_up', 'picked_up'], [$one->refresh()->status, $two->refresh()->status]);
        $this->scanIn($this->a, $lhe, $one);
        $this->scanIn($this->a, $lhe, $two);
        $this->assertSame('received_origin', $one->refresh()->status);
        $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        $this->assertChain($this->a, $one);
        $this->assertChain($this->a, $two);
    }

    public function test_reassigning_moves_the_work_and_keeps_one_open_stop(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        [$bilal, $carla] = [$this->rider($this->a, $lhe), $this->rider($this->a, $lhe, 'Carla Rider')];
        $collector = $this->rider($this->a, $lhe, 'Pia Pickup', ['pickups']);
        $shipment = $this->ready($this->a, $lhe);
        $this->refused('does not deliver', $this->a, fn () => $this->assignTo($this->a, $collector, $shipment));
        $first = $this->assignTo($this->a, $bilal, $shipment);
        $second = $this->assignTo($this->a, $carla, $shipment);
        $this->in($this->a, function () use ($first, $second, $shipment, $carla, $bilal) {
            $this->assertSame('dropped', $first->stops()->sole()->status);
            $this->assertSame('assigned', $second->stops()->sole()->status);
            $this->refused('not on this run', $this->a, fn () => app(RunWork::class)->load($bilal->user, $first, $shipment->pieces()->value('barcode')));
            $this->refused('not yours', $this->a, fn () => app(RunWork::class)->load($bilal->user, $second, $shipment->pieces()->value('barcode')));
            app(RunWork::class)->load($carla->user, $second, $shipment->pieces()->value('barcode'));
        });
        $this->refused('already with a rider', $this->a, fn () => $this->assignTo($this->a, $bilal, $shipment));
        // While a rider has it, no other screen may move it.
        $this->refused($second->number, $this->a, fn () => app(StatusMachine::class)->move($shipment->refresh(), 'on_hold', $this->owner($this->a), ['operation_id' => (string) Str::uuid(), 'remarks' => 'x']));
    }

    public function test_the_proposal_looks_at_area_duty_vehicle_and_workload(): void
    {
        $lhe = $this->branch($this->a, 'LHE');
        $van = $this->in($this->a, fn () => Vehicle::create(['registration' => 'LEA-1', 'type' => 'van', 'capacity_kg' => '5', 'branch_id' => $lhe->id]));
        $small = $this->rider($this->a, $lhe, 'Small Van', ['deliveries'], ['vehicle' => $van->ulid]);
        $far = $this->rider($this->a, $lhe, 'Far Zone', ['deliveries']);
        $off = $this->rider($this->a, $lhe, 'Off Duty', ['deliveries']);
        $this->in($this->a, function () use ($lhe, $far, $small) {
            $zone = Zone::create(['branch_id' => $lhe->id, 'name' => 'Multan', 'cities' => ['Multan'], 'postal_codes' => []]);
            $far->zones()->attach($zone->id, ['tenant_id' => $far->tenant_id]);
            app(RiderManager::class)->checkIn($far);
            app(RiderManager::class)->plan($small, now('Asia/Karachi')->startOfDay()->addHours(8)->utc(), now('Asia/Karachi')->startOfDay()->addHours(18)->utc());
        });
        $karachi = [$this->ready($this->a, $lhe), $this->ready($this->a, $lhe), $this->ready($this->a, $lhe)]; // 2.2 kg each
        $multan = $this->ready($this->a, $lhe, ['receiver' => ['city' => 'Multan', 'name' => 'M', 'phone' => '+92 300 5550101', 'line1' => '1', 'country' => 'PK']]);
        $plan = $this->in($this->a, fn () => app(Planner::class)->propose(collect([...$karachi, $multan])->map->refresh(), now('Asia/Karachi')->toDateString(), 'delivery'));
        $this->assertTrue($plan[$multan->id]['rider']->is($far));
        $this->assertTrue($plan[$karachi[0]->id]['rider']->is($small));
        $this->assertTrue($plan[$karachi[1]->id]['rider']->is($small));
        $this->assertSame([null, 'Every vehicle is full'], [$plan[$karachi[2]->id]['rider'], $plan[$karachi[2]->id]['reason']]);
        $this->assertFalse(collect($plan)->contains(fn ($p) => $p['rider']?->is($off)));
        $this->refused('Too much for the vehicle', $this->a, fn () => $this->assignTo($this->a, $small, ...$karachi));
        $this->in($this->a, fn () => app(Dispatcher::class)->assign($this->owner($this->a), $small, now('Asia/Karachi')->toDateString(), array_map(fn ($s) => $s->ulid, $karachi), [], true));
        $this->assertSame(3, $this->in($this->a, fn () => $small->runs()->sole()->stops()->count()));
    }

    public function test_the_plan_limits_active_riders(): void
    {
        $this->branch($this->a, 'LHE');
        PlanFeature::query()->where('feature_key', 'riders')->update(['value' => 2]);
        $this->in($this->a, function () {
            $add = fn (string $name) => app(RiderManager::class)->create($this->owner($this->a), ['name' => $name, 'email' => "{$name}@x.example"], ['branch' => Branch::query()->value('ulid')], ['deliveries']);
            $first = $add('one');
            $add('two');
            $this->refused('includes 2 riders', $this->a, fn () => $add('three'));
            $this->assertSame(2, Rider::query()->count());
            app(RiderManager::class)->setActive($first, false);
            $add('four');
            $this->refused('includes 2 riders', $this->a, fn () => app(RiderManager::class)->setActive($first, true));
        });
    }
}
