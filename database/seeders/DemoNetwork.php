<?php

namespace Database\Seeders;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\Models\Branch;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Dispatch\RunWork;
use App\Modules\Hub\Bags;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\ManifestItem;
use App\Modules\Hub\ScanDesk;
use App\Modules\Hub\Trips;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Returns;
use App\Modules\RiderApp\ActionInbox;
use App\Modules\RiderApp\Devices;
use App\Modules\RiderApp\Track;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Random\Randomizer;

/**
 * Works through each day of a demo company: vans arrive, riders go out and come back, vans leave.
 * Every step uses the classes behind the screens, so runs, manifests, proofs and custody fit together.
 */
class DemoNetwork
{
    private const CITIES = [
        'Lahore' => [31.5497, 74.3436], 'Rawalpindi' => [33.5984, 73.0441], 'Faisalabad' => [31.4180, 73.0790], 'Multan' => [30.1978, 71.4711], 'Karachi' => [24.8607, 67.0011],
        'Gdynia' => [54.5189, 18.5305], 'Poznan' => [52.4064, 16.9252], 'Krakow' => [50.0647, 19.9450], 'Alexandria' => [31.2001, 29.9187],
    ];

    /** When "now" is on the last day. It ends in the middle of the work, whatever the clock says. */
    private const LAST = 13 * 60;

    /** @var Collection<int, Branch> */
    private Collection $branches;

    /** @var array<int, list<Rider>> by branch */
    private array $riders = [];

    /** @var array<int, Vehicle> the van of each branch */
    private array $vans = [];

    /** @var list<array{0: int, 1: Closure}> minutes after midnight and what happens then */
    private array $events = [];

    private Randomizer $random;

    private User $owner;

    private Carbon $midnight;

    private bool $last = false;

    public function __construct(
        private readonly RiderManager $manager, private readonly Dispatcher $dispatcher, private readonly RunWork $work, private readonly ScanDesk $desk, private readonly Bags $bags,
        private readonly Manifests $manifests, private readonly Trips $trips, private readonly Returns $returns, private readonly StatusMachine $machine,
    ) {}

    /**
     * @param  list<Branch>  $branches
     * @param  list<string>  $names  one rider each; the first branch gets a second one
     */
    public function hire(array $branches, array $names, User $owner, Randomizer $random, string $slug): void
    {
        $this->branches = collect($branches)->keyBy('id');
        $this->owner = $owner;
        $this->random = $random;
        $this->riders = $this->vans = [];

        foreach ($branches as $branch) {
            [$branch->latitude, $branch->longitude] = self::CITIES[$branch->city];
            $branch->save();
            $this->vans[$branch->id] = Vehicle::create(['registration' => "{$branch->code}-".$random->getInt(100, 999), 'type' => 'van', 'capacity_kg' => '900', 'capacity_pieces' => 150, 'branch_id' => $branch->id]);
        }

        $first = $branches[0];
        $city = self::CITIES[$first->city];
        $zone = Zone::create(['name' => "{$first->city} north", 'branch_id' => $first->id, 'polygon' => array_map(fn ($p) => [round($city[0] + $p[0], 6), round($city[1] + $p[1], 6)], [[0, -.09], [.08, -.09], [.09, .02], [.08, .09], [0, .09]])]);

        foreach ($names as $i => $name) {
            $branch = $branches[$i] ?? $first;
            $bike = Vehicle::create(['registration' => "{$branch->code}-".$random->getInt(1000, 9999), 'type' => 'motorcycle', 'capacity_kg' => '80', 'capacity_pieces' => 40, 'branch_id' => $branch->id]);
            $rider = $this->manager->create($owner, ['name' => $name, 'email' => Str::lower(Str::before($name, ' '))."@{$slug}.example", 'phone' => '+000 555 02'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'locale' => 'en'],
                ['branch' => $branch->ulid, 'vehicle' => $bike->ulid, 'employee_code' => 'R-'.(101 + $i), 'licence_no' => 'DL-'.$random->getInt(10000, 99999), 'licence_expires_on' => now()->addMonths(14)->toDateString()], ['pickups', 'deliveries'], $i === 0 ? [$zone->ulid] : []);
            $rider->user->forceFill(['password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()])->save();
            $this->riders[$branch->id][] = $rider;
        }
    }

    /** Where a receiver lives: somewhere around the branch. */
    public function place(Shipment $shipment, Branch $branch): void
    {
        $shipment->update(['receiver_latitude' => $this->near((float) $branch->latitude), 'receiver_longitude' => $this->near((float) $branch->longitude)]);
    }

    /** @param  list<array{0: int, 1: Closure}>  $events  the bookings of that day */
    public function day(Carbon $midnight, array $events, ?Carbon $now = null, ?Closure $more = null): void
    {
        $this->midnight = $now ? $now->copy()->subMinutes(self::LAST) : $midnight;
        $this->last = $now !== null;
        $this->events = $events;
        Carbon::setTestNow($this->midnight->copy()->addHours(8));
        $more && $more();
        $this->at(470, fn () => $this->eachRider(function (Rider $rider) {
            $this->manager->plan($rider, now(), now()->addHours(9));
            $this->manager->checkIn($rider);
            RiderManager::seen($rider, [(string) $rider->branch->latitude, (string) $rider->branch->longitude]);
        }));
        $this->at(490, fn () => $this->unload());
        $this->at(520, fn () => $this->branches->each(fn (Branch $b) => $this->sendOut($b)));
        $this->at(690, fn () => $this->branches->each(fn (Branch $b) => $this->collect($b)));
        $this->at(1050, fn () => $this->branches->each(fn (Branch $b) => $this->load($b)));

        if ($this->last) {
            $this->at(760, fn () => $this->branches->take(2)->each(fn (Branch $b) => $this->load($b)));
            $this->at(775, fn () => $this->prepare());
            $this->at(778, fn () => $this->phones());
        }

        $this->at(960, fn () => $this->eachRun(fn (Run $run) => $this->comeBack($run)));
        $this->at(1000, fn () => $this->eachRider(fn (Rider $rider) => $this->manager->checkOut($rider)));

        while ($this->events !== []) {
            usort($this->events, fn ($a, $b) => $a[0] <=> $b[0]);
            [$minute, $action] = array_shift($this->events);

            if ($this->last && $minute > self::LAST) {
                break;
            }

            Carbon::setTestNow($this->midnight->copy()->addMinutes($minute));
            $action();
        }

        if ($now) {
            $this->eachRider(fn (Rider $rider) => $this->manager->plan($rider, now()->addHours(19), now()->addHours(28)));
        }
    }

    public function at(int $minute, Closure $action): void
    {
        $this->events[] = [$minute, $action];
    }

    /** What comes of a parcel, the same every time it is asked. */
    private function fate(Shipment $shipment): int
    {
        return crc32("{$shipment->tracking_no}!") % 100;
    }

    private function id(): string
    {
        return (string) Str::uuid();
    }

    private function near(float $degrees): string
    {
        return number_format($degrees + $this->random->getInt(-420, 420) / 10000, 7, '.', '');
    }

    private function eachRider(Closure $action): void
    {
        foreach (array_merge(...array_values($this->riders)) as $rider) {
            $action($rider->refresh());
        }
    }

    private function eachRun(Closure $action): void
    {
        Run::query()->with('rider.user', 'branch')->where('status', 'started')->get()->each($action);
    }

    /** Vans of the evening before are counted in. A lost parcel does not turn up; the day after, it is written off. */
    private function unload(): void
    {
        $short = $this->last;

        foreach (Manifest::query()->with(['trip.stops', 'to', 'items.piece.shipment', 'items.bag'])->whereIn('status', ['dispatched', 'receiving'])->get() as $manifest) {
            if ($manifest->status === 'receiving') {
                foreach ($manifest->items->filter->isOpen() as $item) {
                    if ($manifest->dispatched_at->lessThan(now()->subDays(2))) {
                        $this->manifests->settle($this->owner, $manifest, $item, 'lost', 'Not found after a second search of the van and both floors.');
                    }
                }

                continue;
            }

            $this->trips->arrive($this->owner, $manifest->trip, $manifest->trip->stops->last());

            foreach ($manifest->items->map(fn (ManifestItem $i) => $i->bag ? $i->bag->number : $i->piece->barcode)->unique() as $code) {
                $piece = $manifest->items->first(fn (ManifestItem $i) => $i->piece->barcode === $code)?->piece;

                // Today one parcel is not in the van, and someone has to look for it.
                if ($piece && $short) {
                    $short = false;

                    continue;
                }

                if ($piece && $this->fate($piece->shipment) === 19 && $piece->shipment->category === StatusCategory::Transit) {
                    continue;
                }

                $this->manifests->receive($this->owner, $manifest, $code);
            }

            $this->manifests->finishScan($this->owner, $manifest);

            foreach ($manifest->items->pluck('bag')->filter()->unique('id') as $bag) {
                $this->bags->empty($this->owner, $bag->refresh());
            }
        }
    }

    private function sendOut(Branch $branch): void
    {
        foreach ($this->dispatcher->waiting($this->owner, 'delivery')->where('current_branch_id', $branch->id)->where('category', StatusCategory::Failed)->where('status', 'delivery_failed')->get() as $shipment) {
            if ($this->fate($shipment) < 5 && in_array('origin', $this->returns->possible($shipment), true)) {
                $this->returns->ask($this->owner, $shipment, ['kind' => 'origin', 'reason' => 'refused', 'note' => 'The sender wants it back.']);
            }
        }

        $riders = $this->riders[$branch->id] ?? [];

        if ($riders === []) {
            return;
        }

        $today = now(app(TenantContext::class)->tenantOrFail()->timezone)->toDateString();
        $work = $this->dispatcher->waiting($this->owner, 'delivery')->where('current_branch_id', $branch->id)->where('status', '!=', 'delivery_failed')->limit(30)->get()
            ->concat($this->dispatcher->waiting($this->owner, 'return')->where('current_branch_id', $branch->id)->limit(10)->get());

        foreach ($work->split(count($riders)) as $i => $part) {
            $rider = $riders[$i]->refresh();
            $run = $this->dispatcher->assign($this->owner, $rider, $today, $part->pluck('ulid')->all());

            foreach (ShipmentPiece::query()->whereIn('shipment_id', $part->pluck('id'))->where('holder_type', 'branch')->pluck('barcode') as $barcode) {
                $this->work->load($rider->user, $run, $barcode);
            }

            $this->dispatcher->start($rider->user, $run->refresh());
            $minute = 560;

            foreach (RunStop::query()->where('run_id', $run->id)->whereIn('kind', ['delivery', 'return'])->orderBy('sequence')->pluck('id') as $stop) {
                $minute += $this->last ? $this->random->getInt(60, 110) : $this->random->getInt(18, 42); // today's runs are still under way
                $this->at(min($minute, 950), fn () => $this->visit($stop));
            }
        }
    }

    private function visit(int $id): void
    {
        $stop = RunStop::query()->with('run.rider.user', 'shipment')->findOrFail($id);

        if ($stop->status !== 'loaded') {
            return;
        }

        $shipment = $stop->shipment;
        $fate = $this->fate($shipment);
        $rider = $stop->run->rider;
        $position = $shipment->receiver_latitude && $stop->kind === 'delivery' ? [(string) $shipment->receiver_latitude, (string) $shipment->receiver_longitude] : [(string) $rider->branch->latitude, (string) $rider->branch->longitude];
        $first = $shipment->status === 'out_for_delivery' && RunStop::query()->where('shipment_id', $shipment->id)->where('status', 'failed')->doesntExist();
        RiderManager::seen($rider, $position);
        $reason = $stop->kind === 'return' ? null : match (true) {
            $fate < 5 => 'refused', $fate < 7 => 'wrong_address', $fate < 14 && $first => 'unavailable', $fate < 16 && $first => 'no_money', default => null,
        };

        if ($reason) {
            $this->work->fail($rider->user, $stop, ['operation_id' => $this->id(), 'reason' => $reason, 'position' => $position]);

            return;
        }

        $other = $fate % 5 === 0;
        $this->work->deliver($rider->user, $stop, [
            'operation_id' => $this->id(), 'recipient' => $stop->kind === 'return' ? $shipment->sender_name : ($other ? 'Neighbour of '.Str::before($shipment->receiver_name, ' ') : $shipment->receiver_name),
            'relation' => $other ? 'neighbour' : 'self', 'collected' => $stop->kind === 'return' ? null : $shipment->dueOnDelivery()->amount(), 'position' => $position,
            'signature' => $fate % 2 === 0 ? self::signature($fate) : null,
        ]);
    }

    private function collect(Branch $branch): void
    {
        $rider = $this->riders[$branch->id][0] ?? null;
        $waiting = $this->dispatcher->waiting($this->owner, 'pickup')->where('origin_branch_id', $branch->id)->limit(12)->pluck('ulid');

        if (! $rider || $waiting->isEmpty()) {
            return;
        }

        $run = $this->dispatcher->assign($this->owner, $rider->refresh(), now(app(TenantContext::class)->tenantOrFail()->timezone)->toDateString(), $waiting->all());

        if ($run->refresh()->status === 'planned') {
            $this->dispatcher->start($rider->user, $run);
        }

        $minute = 800;

        foreach (RunStop::query()->where('run_id', $run->id)->where('kind', 'pickup')->where('status', 'assigned')->orderBy('sequence')->pluck('id') as $id) {
            $minute += $this->random->getInt(8, 20);
            $this->at(min($minute, 955), function () use ($id, $rider) {
                $stop = RunStop::query()->with('run.rider.user', 'shipment.pieces')->findOrFail($id);

                foreach ($stop->shipment->pieces as $piece) {
                    $this->work->collect($rider->user, $stop, $piece->barcode, [(string) $rider->branch->latitude, (string) $rider->branch->longitude]);
                }
            });
        }
    }

    private function comeBack(Run $run): void
    {
        foreach ($this->dispatcher->carried($run) as $piece) {
            $this->desk->receive($this->owner, $run->branch, $piece->barcode, $this->id());
        }

        $this->dispatcher->finish($run->rider->user, $run->refresh());
    }

    /** Work that is half done when someone opens the demo: a bag being filled and a manifest that has not left. */
    private function prepare(): void
    {
        $delivered = Shipment::query()->with('pieces')->where('category', StatusCategory::Delivered)->whereNull('relation')->whereNotNull('merchant_id')->latest('delivered_at')->limit(3)->get();
        $dispatcher = User::query()->whereHas('roles', fn ($q) => $q->where('key', 'dispatch_officer'))->firstOrFail();

        // One return waits for a decision, one parcel is to be collected from its receiver.
        foreach ([$dispatcher, $this->owner] as $i => $user) {
            if ($shipment = $delivered->get($i)) {
                $this->returns->ask($user, $shipment, ['kind' => 'reverse', 'reason' => $i ? 'unwanted' : 'wrong_item', 'note' => $i ? null : 'The colour is not the one ordered.', 'pieces' => $shipment->pieces->pluck('barcode')->all()]);
            }
        }

        foreach ($this->branches->skip(2) as $from) {
            $shipment = Shipment::query()->with('pieces', 'destination')->where('current_branch_id', $from->id)->where('category', StatusCategory::Facility)->whereNotNull('destination_branch_id')->where('destination_branch_id', '!=', $from->id)->first();

            if ($shipment && $shipment->status !== 'on_hold') {
                $bag = $this->bags->start($this->owner, $from, $shipment->destination, 'forward');
                $this->bags->add($this->owner, $bag, $shipment->pieces->first()->barcode);
                $this->manifests->start($this->owner, $from, $shipment->destination, 'forward');

                return;
            }
        }
    }

    /** In the evening everything for other branches leaves, three pieces or more in a bag. */
    private function load(Branch $from): void
    {
        $stock = Shipment::query()->with('pieces')->whereNull('closed_at')->where('current_branch_id', $from->id)->whereDoesntHave('openStop')
            ->whereIn('category', [StatusCategory::Facility, StatusCategory::Returning])->orderBy('id')->get();

        foreach (['forward' => $stock->where('category', StatusCategory::Facility)->groupBy('destination_branch_id'), 'return' => $stock->where('category', StatusCategory::Returning)->groupBy('origin_branch_id')] as $kind => $groups) {
            foreach ($groups as $id => $shipments) {
                $to = $this->branches->get($id);
                $codes = $shipments->flatMap(fn (Shipment $s) => $s->pieces->where('holder_type', 'branch')->pluck('barcode'));

                if (! $to || $to->is($from) || $codes->isEmpty()) {
                    continue;
                }

                $trip = $this->trips->plan($this->owner, $this->vans[$from->id], [['branch' => $from->id, 'at' => now()], ['branch' => $to->id, 'at' => now()->addHours(12)]], ['driver_name' => $this->pick(['Sami Yousaf', 'Greg Olsen', 'Dario Conti'])]);
                $manifest = $this->manifests->start($this->owner, $from, $to, $kind, $trip);

                if ($codes->count() >= 3 && $shipments->doesntContain(fn (Shipment $s) => $this->fate($s) === 19)) {
                    $bag = $this->bags->start($this->owner, $from, $to, $kind);
                    $codes->each(fn (string $code) => $this->bags->add($this->owner, $bag, $code));
                    $this->bags->seal($this->owner, $bag->refresh(), 'S-'.$this->random->getInt(100000, 999999));
                    $codes = collect([$bag->number]);
                }

                $codes->each(fn (string $code) => $this->manifests->add($this->owner, $manifest, $code));
                $this->trips->depart($this->owner, $trip->refresh(), $trip->stops()->orderBy('sequence')->firstOrFail(), $this->manifests);
            }
        }
    }

    /** Riders with the app: a phone, the way of the day so far, and one action that came too late. */
    private function phones(): void
    {
        foreach ($this->branches->values() as $i => $branch) {
            foreach (array_slice($this->riders[$branch->id] ?? [], 0, 1) as $rider) {
                [$device] = app(Devices::class)->signIn($rider->user, ['installation' => $this->id(), 'name' => ['Samsung Galaxy A16', 'Xiaomi Redmi 14C', 'iPhone 15'][$i % 3], 'platform' => $i % 3 === 2 ? 'ios' : 'android', 'version' => '1.0.0'], 'en');
                $stops = RunStop::query()->with('shipment')->whereHas('run', fn ($q) => $q->where('rider_id', $rider->id)->where('status', 'started'))->where('status', 'done')->where('kind', 'delivery')->whereNotNull('closed_at')->orderBy('closed_at')->get();
                $from = [(float) $branch->latitude, (float) $branch->longitude, now()->startOfMinute()->subMinutes(self::LAST - 520)];
                /** @var list<array{at: string, latitude: float, longitude: float, accuracy: string}> $points */
                $points = [];

                foreach ($stops as $stop) {
                    $to = [(float) $stop->shipment->receiver_latitude, (float) $stop->shipment->receiver_longitude, $stop->closed_at];

                    for ($n = 1; $n <= 6; $n++) {
                        $points[] = ['at' => $from[2]->copy()->addSeconds((int) ($from[2]->diffInSeconds($to[2]) * $n / 6))->toIso8601String(), 'latitude' => $from[0] + ($to[0] - $from[0]) * $n / 6, 'longitude' => $from[1] + ($to[1] - $from[1]) * $n / 6, 'accuracy' => '12'];
                    }

                    $from = $to;
                }

                app(Track::class)->add($rider, now(), $points);

                if ($i === 0 && $stop = $stops->first()) {
                    app(ActionInbox::class)->receive($rider, $device, now(), false, [['uuid' => $this->id(), 'kind' => 'stop.deliver', 'at' => $stop->closed_at->copy()->addMinutes(2)->toIso8601String(), 'data' => ['stop' => $stop->ulid, 'recipient' => 'Neighbour at no. 14', 'relation' => 'neighbour', 'note' => 'Saved a second time after the phone was restarted']]]);
                }
            }
        }
    }

    /** Two of a hundred are held or cancelled before anything else happens. */
    public function mayStop(Shipment $shipment): void
    {
        $fate = $this->fate($shipment);
        $step = match (true) {
            $fate === 99 && $shipment->status === 'booked' => ['cancelled', 'Sender changed their mind'],
            $fate >= 97 && $shipment->status === 'received_origin' => ['on_hold', 'Waiting for the full address'],
            default => null,
        };

        if ($step) {
            try {
                $this->machine->move($shipment, $step[0], $this->owner, ['operation_id' => $this->id(), 'remarks' => $step[1]]);
            } catch (DomainRuleViolation) {
                // It has moved on already.
            }
        }
    }

    private static function signature(int $seed): UploadedFile
    {
        $image = imagecreatetruecolor(600, 200);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 4);
        $ink = (int) imagecolorallocate($image, 20, 34, 42);
        $at = [60, 110];

        for ($x = 60; $x < 520; $x += 6) {
            $to = [$x + 6, (int) (105 + 46 * sin($x / (13 + $seed % 9)) * cos($x / (70 + $seed)))];
            imageline($image, $at[0], $at[1], $to[0], $to[1], $ink);
            $at = $to;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'sig');
        imagepng($image, $path);
        register_shutdown_function(fn () => @unlink($path));

        return new UploadedFile($path, 'signature.png', 'image/png', null, true);
    }

    /** @param  list<string>  $from */
    private function pick(array $from): string
    {
        return $from[$this->random->getInt(0, count($from) - 1)];
    }
}
