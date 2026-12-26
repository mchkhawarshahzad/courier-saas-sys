<?php

namespace Tests\Support;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\RunWork;
use App\Modules\Hub\ScanDesk;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\CustodyEvent;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Support\Str;

/** Riders, runs and scans, done through the classes the screens use. */
trait Network
{
    use Operations;

    protected function rider(Tenant $tenant, Branch $branch, string $name = 'Bilal Rider', array $work = ['pickups', 'deliveries'], array $details = []): Rider
    {
        return $this->in($tenant, function () use ($tenant, $branch, $name, $work, $details) {
            $rider = app(RiderManager::class)->create($this->owner($tenant), ['name' => $name, 'email' => Str::slug($name).uniqid().'@rider.example', 'phone' => '+92 300 7778889'], ['branch' => $branch->ulid, ...$details], $work);
            $rider->user->forceFill(['password' => self::PASSWORD, 'email_verified_at' => now()])->save();

            return $rider;
        });
    }

    protected function assignTo(Tenant $tenant, Rider $rider, Shipment ...$shipments): Run
    {
        return $this->in($tenant, fn () => app(Dispatcher::class)->assign($this->owner($tenant), $rider->fresh(), now($tenant->timezone)->toDateString(), array_map(fn ($s) => $s->ulid, $shipments)));
    }

    /** Every piece onto the run, then off it goes. */
    protected function sendOut(Tenant $tenant, Rider $rider, Shipment ...$shipments): Run
    {
        $run = $this->assignTo($tenant, $rider, ...$shipments);

        return $this->in($tenant, function () use ($rider, $run, $shipments) {
            foreach ($shipments as $shipment) {
                foreach ($shipment->pieces()->get() as $piece) {
                    app(RunWork::class)->load($rider->user, $run, $piece->barcode);
                }
            }

            // A parcel put on a run that is on its way goes out at once.
            if ($run->refresh()->status !== 'started') {
                app(Dispatcher::class)->start($rider->user, $run);
            }

            return $run->refresh();
        });
    }

    protected function stopOf(Tenant $tenant, Shipment $shipment): RunStop
    {
        return $this->in($tenant, fn () => RunStop::query()->with('run.rider.user')->where('shipment_id', $shipment->id)->latest('id')->firstOrFail());
    }

    protected function handOver(Tenant $tenant, Shipment $shipment, array $data = [], ?RunStop $stop = null)
    {
        $stop ??= $this->stopOf($tenant, $shipment);

        return $this->in($tenant, fn () => app(RunWork::class)->deliver($stop->run->rider->user, $stop, ['operation_id' => (string) Str::uuid(), 'recipient' => 'Rafiq Receiver', ...$data]));
    }

    protected function fails(Tenant $tenant, Shipment $shipment, string $reason, array $data = []): void
    {
        $stop = $this->stopOf($tenant, $shipment);
        $this->in($tenant, fn () => app(RunWork::class)->fail($stop->run->rider->user, $stop, ['operation_id' => (string) Str::uuid(), 'reason' => $reason, ...$data]));
    }

    protected function scanIn(Tenant $tenant, Branch $branch, Shipment $shipment): Shipment
    {
        return $this->in($tenant, function () use ($tenant, $branch, $shipment) {
            foreach ($shipment->pieces()->get() as $piece) {
                app(ScanDesk::class)->receive($this->owner($tenant), $branch, $piece->barcode, (string) Str::uuid());
            }

            return $shipment->refresh();
        });
    }

    /** A parcel that stands at the branch where it is delivered. */
    protected function ready(Tenant $tenant, Branch $branch, array $change = []): Shipment
    {
        $shipment = $this->book($tenant, $branch, ['destination_branch' => $branch->ulid, ...$change]);
        $this->scanIn($tenant, $branch, $shipment);

        return $shipment;
    }

    protected function refused(string $text, Tenant $tenant, Closure $action): void
    {
        try {
            $this->in($tenant, $action);
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString($text, $e->getMessage());

            return;
        }

        $this->fail("Nothing refused it. Expected: {$text}");
    }

    /** From the sender to now, every hand-over starts where the one before ended. */
    protected function assertChain(Tenant $tenant, Shipment $shipment): void
    {
        $this->in($tenant, function () use ($shipment) {
            foreach ($shipment->pieces()->get() as $piece) {
                $events = CustodyEvent::query()->where('piece_id', $piece->id)->orderBy('id')->get();
                $this->assertGreaterThan(0, $events->count());
                $held = null;

                foreach ($events as $event) {
                    if ($held !== null) {
                        $this->assertSame($held, [$event->from_type, $event->from_id], "The chain of {$piece->barcode} has a gap at {$event->to_name}.");
                    }

                    $held = [$event->to_type, $event->to_id];
                }

                $this->assertSame($held, [$piece->holder_type, $piece->holder_id], "{$piece->barcode} is not where its chain ends.");
            }
        });
    }
}
