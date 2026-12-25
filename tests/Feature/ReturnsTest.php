<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\RunWork;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Trips;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Returns;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\Network;
use Tests\TestCase;

class ReturnsTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $a;

    private User $owner;

    private Branch $lhe;

    private Branch $khi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->a = $this->tenant('alpha');
        $this->rates($this->a);
        $this->owner = $this->owner($this->a);
        $this->lhe = $this->branch($this->a, 'LHE');
        $this->khi = $this->branch($this->a, 'KHI', 'Karachi');
    }

    /** One manifest from one branch to another. */
    private function haul(Shipment $shipment, Branch $from, Branch $to, string $kind = 'forward'): void
    {
        $this->in($this->a, function () use ($shipment, $from, $to, $kind) {
            $van = Vehicle::query()->firstOrCreate(['registration' => 'TRK-1'], ['type' => 'truck', 'branch_id' => $from->id]);
            $trip = app(Trips::class)->plan($this->owner, $van, [['branch' => $from->id, 'at' => null], ['branch' => $to->id, 'at' => null]], ['driver_name' => 'Dost']);
            $manifests = app(Manifests::class);
            $manifest = $manifests->start($this->owner, $from, $to, $kind, $trip);

            foreach ($shipment->pieces()->pluck('barcode') as $code) {
                $manifests->add($this->owner, $manifest, $code);
            }

            $manifests->dispatch($this->owner, $manifest);

            foreach ($shipment->pieces()->pluck('barcode') as $code) {
                $manifests->receive($this->owner, $manifest, $code);
            }
        });
        $shipment->refresh();
    }

    private function ask(Shipment $shipment, array $data): ShipmentReturn
    {
        return $this->in($this->a, fn () => app(Returns::class)->ask($this->owner, $shipment->refresh(), ['reason' => 'refused', ...$data])->refresh());
    }

    public function test_a_refused_parcel_goes_all_the_way_back(): void
    {
        $shop = $this->merchant($this->a);
        $shipment = $this->book($this->a, $this->lhe, ['destination_branch' => $this->khi->ulid, 'merchant' => $shop->ulid]);
        $this->scanIn($this->a, $this->lhe, $shipment);
        $this->haul($shipment, $this->lhe, $this->khi);
        $rider = $this->rider($this->a, $this->khi);
        $this->sendOut($this->a, $rider, $shipment);
        $this->fails($this->a, $shipment, 'refused');
        $this->assertSame('delivery_failed', $shipment->refresh()->status);
        $this->scanIn($this->a, $this->khi, $shipment);
        $return = $this->ask($shipment, ['kind' => 'origin', 'charge' => '150']);
        $this->assertSame(['authorised', '150.0000', 'return_initiated'], [$return->status, (string) $return->charge, $shipment->refresh()->status]);
        $this->refused('not yet at', $this->a, fn () => app(Returns::class)->handOver($this->owner, $return, ['operation_id' => (string) Str::uuid(), 'recipient' => 'Ayesha']));
        $this->refused('is a return', $this->a, fn () => $this->haul($shipment, $this->khi, $this->lhe));
        $this->haul($shipment, $this->khi, $this->lhe, 'return');
        $this->assertSame(['returning', $this->lhe->id], [$shipment->status, $shipment->current_branch_id]);

        $home = $this->rider($this->a, $this->lhe, 'Home Rider');
        $this->sendOut($this->a, $home, $shipment);
        $this->handOver($this->a, $shipment, ['recipient' => 'Ayesha']);
        $this->assertSame('returned', $shipment->refresh()->status);
        $this->in($this->a, function () use ($return, $shop) {
            $this->assertSame('completed', $return->refresh()->status);
            $user = $this->portalUser($this->a, $shop);
            $this->refused('Describe', $this->a, fn () => app(Returns::class)->answer($user, $return, false, null));
            app(Returns::class)->answer($user, $return, false, 'Box is wet');
            $this->refused('not waiting', $this->a, fn () => app(Returns::class)->answer($user, $return, true, null));
        });
        $this->assertChain($this->a, $shipment);
    }

    public function test_the_sender_can_collect_a_return_at_the_counter(): void
    {
        $shipment = $this->ready($this->a, $this->lhe);
        $return = $this->ask($shipment, ['kind' => 'origin', 'reason' => 'merchant']);
        $this->in($this->a, function () use ($return, $shipment) {
            app(Returns::class)->handOver($this->owner, $return, ['operation_id' => (string) Str::uuid(), 'recipient' => 'Sana']);
            $this->assertSame(['completed', 'Sana', 'returned'], [$return->refresh()->status, $return->handed_to, $shipment->refresh()->status]);
        });
        $this->assertChain($this->a, $shipment);
    }

    public function test_some_pieces_can_be_returned_while_the_rest_goes_on(): void
    {
        $shipment = $this->ready($this->a, $this->lhe, ['pieces' => [['weight' => '1'], ['weight' => '2']]]);
        $codes = $this->in($this->a, fn () => $shipment->pieces()->pluck('barcode'));
        $this->refused('all pieces', $this->a, fn () => $this->ask($shipment, ['kind' => 'part', 'pieces' => $codes->all()]));
        $return = $this->ask($shipment, ['kind' => 'part', 'pieces' => [$codes[1]]]);
        $this->in($this->a, function () use ($shipment, $return, $codes) {
            $this->assertSame([$shipment->tracking_no.'-R1', 'return_initiated'], [$return->shipment->tracking_no, $return->shipment->status]);
            $this->assertSame([$codes[0]], $shipment->refresh()->pieces()->pluck('barcode')->all());
            $this->assertSame('received_origin', $shipment->status);
        });
        $this->sendOut($this->a, $this->rider($this->a, $this->lhe), $shipment);
        $this->handOver($this->a, $shipment);
        $this->assertSame('delivered', $shipment->refresh()->status);
        // The totals of the first shipment were not touched.
        $this->assertGreaterThan(0, (float) $shipment->total_amount);
    }

    public function test_an_exchange_swaps_the_parcels_at_one_door(): void
    {
        $shipment = $this->ready($this->a, $this->lhe);
        $rider = $this->rider($this->a, $this->lhe);
        $first = $this->sendOut($this->a, $rider, $shipment);
        $this->handOver($this->a, $shipment);
        $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $first));
        $piece = $this->in($this->a, fn () => $shipment->pieces()->value('barcode'));
        $return = $this->ask($shipment, ['kind' => 'exchange', 'reason' => 'wrong_item', 'pieces' => [$piece]]);
        [$back, $new] = $this->in($this->a, fn () => [$return->reverse, $return->exchange]);
        $this->assertSame([$shipment->receiver_name, $shipment->sender_name, 'reverse'], [$back->sender_name, $back->receiver_name, $back->relation]);
        $this->scanIn($this->a, $this->lhe, $new);
        $run = $this->assignTo($this->a, $rider, $new);
        $this->in($this->a, function () use ($run, $rider, $new) {
            $this->assertSame(['delivery', 'pickup'], $run->stops()->pluck('kind')->all());
            app(RunWork::class)->load($rider->user, $run, $new->pieces()->value('barcode'));
            app(Dispatcher::class)->start($rider->user, $run);
        });
        $this->in($this->a, fn () => app(RunWork::class)->collect($rider->user, $this->stopOf($this->a, $back), $back->pieces()->value('barcode')));
        $this->handOver($this->a, $new);
        $this->assertSame(['delivered', 'picked_up', 'authorised'], [$new->refresh()->status, $back->refresh()->status, $return->unsetRelations()->refresh()->status]);
        $this->scanIn($this->a, $this->lhe, $back);
        $this->in($this->a, fn () => app(Dispatcher::class)->finish($rider->user, $run));
        // It has only one branch to pass, so it is ready for the sender at once.
        $this->assertSame('received_origin', $back->refresh()->status);
        $this->sendOut($this->a, $rider, $back->refresh());
        $this->handOver($this->a, $back, ['recipient' => 'Sana', 'collected' => $this->in($this->a, fn () => $back->dueOnDelivery()->amount())]);
        $this->assertSame(['completed', 'Sana'], [$return->unsetRelations()->refresh()->status, $return->handed_to]);
        $this->assertChain($this->a, $back);
    }

    public function test_a_decision_needs_the_right_and_can_be_no(): void
    {
        $shipment = $this->ready($this->a, $this->lhe);
        $clerk = $this->staff($this->a, 'cashier');
        $return = $this->in($this->a, fn () => app(Returns::class)->ask($clerk, $shipment, ['kind' => 'origin', 'reason' => 'merchant'])->refresh());
        $this->assertSame('requested', $return->status);
        $this->refused('already has an open return', $this->a, fn () => $this->ask($shipment, ['kind' => 'origin']));
        $this->refused('does not allow', $this->a, fn () => app(Returns::class)->authorise($clerk, $return));
        $this->in($this->a, fn () => app(Returns::class)->decline($this->owner, $return, 'Deliver it'));
        $this->assertSame(['declined', 'received_origin'], [$return->refresh()->status, $shipment->refresh()->status]);
        $this->refused('decided already', $this->a, fn () => app(Returns::class)->authorise($this->owner, $return));
    }
}
