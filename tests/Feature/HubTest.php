<?php

namespace Tests\Feature;

use App\Modules\Branches\Models\Branch;
use App\Modules\Hub\Bags;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Bag;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\Trip;
use App\Modules\Hub\Trips;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Network;
use Tests\TestCase;

class HubTest extends TestCase
{
    use Network, RefreshDatabase;

    private Tenant $a;

    private User $owner;

    private Branch $lhe;

    private Branch $mux;

    private Branch $khi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->a = $this->tenant('alpha');
        $this->rates($this->a);
        $this->owner = $this->owner($this->a);
        $this->lhe = $this->branch($this->a, 'LHE');
        $this->mux = $this->branch($this->a, 'MUX', 'Multan');
        $this->khi = $this->branch($this->a, 'KHI', 'Karachi');
    }

    private function parcel(int $pieces = 1): Shipment
    {
        $shipment = $this->book($this->a, $this->lhe, ['destination_branch' => $this->khi->ulid, 'pieces' => array_fill(0, $pieces, ['weight' => '1'])]);

        return $this->scanIn($this->a, $this->lhe, $shipment);
    }

    private function trip(Branch ...$stops): Trip
    {
        $van = Vehicle::query()->firstOrCreate(['registration' => 'TRK-1'], ['type' => 'truck', 'branch_id' => $this->lhe->id]);

        return app(Trips::class)->plan($this->owner, $van, array_map(fn ($b) => ['branch' => $b->id, 'at' => null], $stops), ['driver_name' => 'Dost']);
    }

    private function codes(Shipment $shipment): array
    {
        return $shipment->pieces()->orderBy('id')->pluck('barcode')->all();
    }

    public function test_a_sealed_bag_travels_through_a_hub(): void
    {
        $shipment = $this->parcel(2);
        $this->in($this->a, function () use ($shipment) {
            [$bags, $manifests, $trips] = [app(Bags::class), app(Manifests::class), app(Trips::class)];
            $bag = $bags->start($this->owner, $this->lhe, $this->khi, 'forward');
            [$p1, $p2] = $this->codes($shipment);
            $bags->add($this->owner, $bag, $p1);
            $this->assertSame('received_origin', $shipment->refresh()->status);
            $bags->add($this->owner, $bag, $p2);
            $this->assertSame('bagged', $shipment->refresh()->status);
            $bags->seal($this->owner, $bag, 'S-1');
            $this->refused('sealed', $this->a, fn () => $bags->add($this->owner, $bag, $p1));
            $bags->reopen($this->owner, $bag, 'Wrong seal');
            $this->assertStringContainsString('Wrong seal (S-1)', $bag->events()->where('kind', 'reopened')->sole()->note);
            $bags->seal($this->owner, $bag, 'S-2');

            $trip = $this->trip($this->lhe, $this->mux, $this->khi);
            $manifest = $manifests->start($this->owner, $this->lhe, $this->mux, 'forward', $trip);
            $this->assertSame(2, $manifests->add($this->owner, $manifest, $bag->number));
            $this->refused('off its manifest', $this->a, fn () => $bags->reopen($this->owner, $bag, 'x'));
            $manifests->dispatch($this->owner, $manifest);
            $this->assertSame('dispatched_origin', $shipment->refresh()->status);
            $this->assertNull($shipment->current_branch_id);
            $this->assertSame('ok', $manifests->receive($this->owner, $manifest, $bag->number)['result'] === 'received' ? 'ok' : 'no');
            $this->assertSame(['received_hub', $this->mux->id], [$shipment->refresh()->status, $shipment->current_branch_id]);
            $this->assertSame(0, $manifests->finishScan($this->owner, $manifest));
            $this->assertSame('closed', $manifest->refresh()->status);
            $this->assertNotNull($trip->stops()->where('branch_id', $this->mux->id)->sole()->arrived_at);

            // On to the destination, in the same bag.
            $this->assertSame('arrived', $bag->refresh()->status);
        });
    }

    public function test_differences_must_be_settled_before_a_manifest_closes(): void
    {
        [$ok, $gone, $broken, $extra] = [$this->parcel(), $this->parcel(2), $this->parcel(), $this->parcel()];
        $this->in($this->a, function () use ($ok, $gone, $broken, $extra) {
            $manifests = app(Manifests::class);
            $manifest = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));

            foreach ([$ok, $gone, $broken] as $s) {
                foreach ($this->codes($s) as $code) {
                    $manifests->add($this->owner, $manifest, $code);
                }
            }

            $this->refused('not left yet', $this->a, fn () => $manifests->receive($this->owner, $manifest, $this->codes($ok)[0]));
            $manifests->dispatch($this->owner, $manifest);
            $this->refused('has left', $this->a, fn () => $manifests->add($this->owner, $manifest, $this->codes($extra)[0]));
            $manifests->receive($this->owner, $manifest, $this->codes($ok)[0]);
            $this->refused('already scanned', $this->a, fn () => $manifests->receive($this->owner, $manifest, $this->codes($ok)[0]));
            $manifests->receive($this->owner, $manifest, $this->codes($gone)[0]);
            $this->assertSame('dispatched_origin', $gone->refresh()->status);
            $this->refused('Describe the damage', $this->a, fn () => $manifests->receive($this->owner, $manifest, $this->codes($broken)[0], ['damaged' => true]));
            $manifests->receive($this->owner, $manifest, $this->codes($broken)[0], ['damaged' => true, 'note' => 'Crushed']);
            $this->assertSame('extra', $manifests->receive($this->owner, $manifest, $this->codes($extra)[0])['result']);
            $this->assertSame('received_destination', $extra->refresh()->status);
            $this->assertSame(1, $manifests->finishScan($this->owner, $manifest));
            $this->assertSame('receiving', $manifest->refresh()->status);

            $row = fn (string $result) => $manifest->items()->where('result', $result)->sole();
            $manifests->settle($this->owner, $manifest, $row('missing'), 'lost', 'Fell off');
            $this->assertSame('received_destination', $gone->refresh()->status);
            $manifests->settle($this->owner, $manifest, $row('damaged'), 'stop', 'Unusable');
            $this->assertSame('damaged', $broken->refresh()->status);
            $this->assertSame('receiving', $manifest->refresh()->status);
            $manifests->settle($this->owner, $manifest, $row('extra'), 'keep', 'Added late');
            $this->assertSame('closed', $manifest->refresh()->status);
        });

        foreach ([$ok, $gone, $broken, $extra] as $s) {
            $this->assertChain($this->a, $s);
        }
    }

    public function test_a_missing_parcel_that_turns_up_later_is_put_right_everywhere(): void
    {
        $shipment = $this->parcel();
        $this->in($this->a, function () use ($shipment) {
            $manifests = app(Manifests::class);
            [$code] = $this->codes($shipment);
            $first = $manifests->start($this->owner, $this->lhe, $this->mux, 'forward', $this->trip($this->lhe, $this->mux));
            $manifests->add($this->owner, $first, $code);
            $second = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));
            $this->refused($first->number, $this->a, fn () => $manifests->add($this->owner, $second, $code));
            $other = $this->parcel();
            $manifests->add($this->owner, $second, $this->codes($other)[0]);
            $manifests->dispatch($this->owner, $first);
            $manifests->dispatch($this->owner, $second);
            $manifests->finishScan($this->owner, $first);
            $manifests->receive($this->owner, $second, $code);
            $this->assertSame('elsewhere', $first->items()->sole()->settlement);
            $manifests->finishScan($this->owner, $first);
            $this->assertSame('closed', $first->refresh()->status);
            $this->assertSame([$this->khi->id, 'received_destination'], [$shipment->refresh()->current_branch_id, $shipment->status]);
        });
        $this->assertChain($this->a, $shipment);
    }

    public function test_a_broken_seal_means_counting_every_piece(): void
    {
        [$one, $two] = [$this->parcel(), $this->parcel()];
        $this->in($this->a, function () use ($one, $two) {
            [$bags, $manifests] = [app(Bags::class), app(Manifests::class)];
            $bag = $bags->start($this->owner, $this->lhe, $this->khi, 'forward');
            $bags->add($this->owner, $bag, $this->codes($one)[0]);
            $bags->add($this->owner, $bag, $this->codes($two)[0]);
            $bags->seal($this->owner, $bag, 'S-9');
            $manifest = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));
            $manifests->add($this->owner, $manifest, $bag->number);
            $manifests->dispatch($this->owner, $manifest);
            $this->refused('Scan the bag first', $this->a, fn () => $manifests->receive($this->owner, $manifest, $this->codes($one)[0]));
            $this->assertSame('broken', $manifests->receive($this->owner, $manifest, $bag->number, ['seal' => 'broken'])['result']);
            $manifests->receive($this->owner, $manifest, $this->codes($one)[0]);
            $this->assertSame('dispatched_origin', $two->refresh()->status);
            $manifests->finishScan($this->owner, $manifest);
            $manifests->settle($this->owner, $manifest, $manifest->items()->where('result', 'missing')->sole(), 'not_sent', 'Still on the shelf');
            $this->assertSame('closed', $manifest->refresh()->status);
            $this->assertSame($this->lhe->id, $two->refresh()->current_branch_id);
            // It can be sent again.
            $again = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));
            $manifests->add($this->owner, $again, $this->codes($two)[0]);
            $manifests->dispatch($this->owner, $again);
            $manifests->receive($this->owner, $again, $this->codes($two)[0]);
            $this->assertSame('received_destination', $two->refresh()->status);
        });
        $this->assertChain($this->a, $two);
    }

    public function test_an_arrived_bag_is_emptied_and_what_was_not_inside_is_lost(): void
    {
        [$one, $two] = [$this->parcel(), $this->parcel()];
        $this->in($this->a, function () use ($one, $two) {
            [$bags, $manifests] = [app(Bags::class), app(Manifests::class)];
            $bag = $bags->start($this->owner, $this->lhe, $this->khi, 'forward');
            $bags->add($this->owner, $bag, $this->codes($one)[0]);
            $bags->add($this->owner, $bag, $this->codes($two)[0]);
            $bags->seal($this->owner, $bag, 'S-9');
            $manifest = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));
            $manifests->add($this->owner, $manifest, $bag->number);
            $this->refused('has not arrived', $this->a, fn () => $bags->empty($this->owner, $bag));
            $manifests->dispatch($this->owner, $manifest);
            $manifests->receive($this->owner, $manifest, $bag->number);
            $this->refused('Describe', $this->a, fn () => $bags->empty($this->owner, $bag, $this->codes($two)));
            $bags->empty($this->owner, $bag, $this->codes($two), 'Seal was fine');
            $this->assertSame(['received_destination', 'lost', 'emptied'], [$one->refresh()->status, $two->refresh()->status, Bag::query()->sole()->status]);
        });
    }

    public function test_only_people_of_the_branch_work_on_its_manifests(): void
    {
        $shipment = $this->parcel();
        $clerk = $this->staff($this->a, 'branch_manager');
        $this->assign($this->a, $clerk, [$this->khi->ulid => 'branch']);
        $this->in($this->a, function () use ($shipment, $clerk) {
            $manifests = app(Manifests::class);
            $manifest = $manifests->start($this->owner, $this->lhe, $this->khi, 'forward', $this->trip($this->lhe, $this->khi));
            $manifests->add($this->owner, $manifest, $this->codes($shipment)[0]);
            $this->refused('not at a branch', $this->a, fn () => $manifests->dispatch($clerk, $manifest));
            $manifests->dispatch($this->owner, $manifest);
            $manifests->receive($clerk, $manifest, $this->codes($shipment)[0]);
            $manifests->finishScan($clerk, $manifest);
            $this->assertSame('closed', Manifest::query()->sole()->status);
        });
    }
}
