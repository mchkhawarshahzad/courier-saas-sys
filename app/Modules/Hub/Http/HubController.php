<?php

namespace App\Modules\Hub\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Hub\Bags;
use App\Modules\Hub\Manifests;
use App\Modules\Hub\Models\Bag;
use App\Modules\Hub\Models\BagItem;
use App\Modules\Hub\Models\Manifest;
use App\Modules\Hub\Models\ManifestItem;
use App\Modules\Hub\Models\Trip;
use App\Modules\Hub\Models\TripStop;
use App\Modules\Hub\ScanDesk;
use App\Modules\Hub\Trips;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Scan desk, bags, manifests and trips. Handling needs "shipments.handle"; the routes check it. */
class HubController
{
    public function __construct(
        private readonly BranchAccess $access,
        private readonly Bags $bags,
        private readonly Manifests $manifests,
        private readonly Trips $trips,
        private readonly StatusMachine $machine,
        private readonly TenantContext $context,
    ) {}

    public function desk(Request $request): View
    {
        $branches = $this->access->workplaces($request->user());

        return view('tenant.hub.receive', ['branches' => $branches, 'branch' => $branches->firstWhere('ulid', $request->query('branch')) ?? $branches->first()]);
    }

    public function receive(Request $request, ScanDesk $desk): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60'], 'branch' => ['required', 'string', 'size:26']]);
        $before = now()->startOfSecond();
        $piece = $desk->receive($request->user(), $this->workplace($request, $data['branch']), $data['code'], (string) Str::uuid());

        // Accepting the parcel put the sender's payment into the till, so it must be taken now.
        $paid = CashCollection::query()->where('shipment_id', $piece->shipment_id)->where('kind', 'sender')->where('collected_at', '>=', $before)->first();

        if ($paid) {
            return $this->scanned($request, $piece->barcode, __('Take :amount from the sender.', ['amount' => $paid->money('amount')->format()]), 'warn');
        }

        return $this->scanned($request, $piece->barcode, $this->machine->statuses()[$piece->shipment->status]->label.' · '.__('to :city', ['city' => $piece->shipment->receiver_city]));
    }

    public function bags(Request $request): View
    {
        $filters = array_filter($request->validate(['state' => ['nullable', Rule::in(array_keys(Bag::STATES))], 'q' => ['nullable', 'string', 'max:40']]));

        return view('tenant.hub.bags', [
            'filters' => $filters, ...$this->places($request),
            'bags' => Bag::query()->visibleTo($request->user())->with(['origin', 'destination'])->withCount('contents')->when($filters['state'] ?? null, fn ($q, $v) => $q->where('status', $v), fn ($q) => $q->when(! isset($filters['q']), fn ($q) => $q->where('status', '!=', 'emptied')))
                ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', $v)->orWhere('seal_no', $v)))->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function storeBag(Request $request): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string', 'size:26'], 'to' => ['required', 'string', 'size:26'], 'kind' => ['required', Rule::in(array_keys(Bag::KINDS))]]);

        return redirect()->route('tenant.hub.bags.show', $this->bags->start($request->user(), $this->workplace($request, $data['from']), $this->branch($data['to']), $data['kind']));
    }

    public function bag(Request $request, Bag $bag): View
    {
        return view('tenant.hub.bag', [
            'bag' => $bag->load(['origin', 'destination', 'events.user', 'events.branch']), 'statuses' => $this->machine->statuses(),
            'contents' => ($bag->status === 'emptied' ? $bag->items() : $bag->contents())->with('piece.shipment')->get(),
            'manifests' => Manifest::query()->whereIn('id', ManifestItem::query()->where('bag_id', $bag->id)->select('manifest_id'))->get(),
            'here' => $this->access->sees($request->user(), $bag->origin_branch_id), 'there' => $this->access->sees($request->user(), $bag->destination_branch_id),
        ]);
    }

    public function scanBag(Request $request, Bag $bag): JsonResponse|RedirectResponse
    {
        $piece = $this->bags->add($request->user(), $bag, $request->validate(['code' => ['required', 'string', 'max:60']])['code']);

        return $this->scanned($request, $piece->barcode, __('to :city', ['city' => $piece->shipment->receiver_city]));
    }

    public function unscanBag(Request $request, Bag $bag, int $item): RedirectResponse
    {
        $this->bags->remove($request->user(), $bag, BagItem::query()->where('bag_id', $bag->id)->findOrFail($item));

        return back()->with('status', __('Taken out of the bag.'));
    }

    public function seal(Request $request, Bag $bag): RedirectResponse
    {
        $this->bags->seal($request->user(), $bag, strtoupper(trim($request->validate(['seal' => ['required', 'string', 'max:40']])['seal'])));

        return back()->with('status', __('Bag sealed.'));
    }

    public function reopen(Request $request, Bag $bag): RedirectResponse
    {
        $this->bags->reopen($request->user(), $bag, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']);

        return back()->with('status', __('Bag opened again.'));
    }

    public function emptyBag(Request $request, Bag $bag): RedirectResponse
    {
        $data = $request->validate(['absent' => ['nullable', 'array'], 'absent.*' => ['string', 'max:60'], 'note' => ['nullable', 'string', 'max:300', 'required_with:absent']], ['note.required_with' => __('Describe what happened to the missing parcels.')]);
        $this->bags->empty($request->user(), $bag, array_values($data['absent'] ?? []), $data['note'] ?? null);

        return back()->with('status', __('Bag emptied. Its parcels are in stock.'));
    }

    public function manifests(Request $request): View
    {
        $filters = array_filter($request->validate(['view' => ['nullable', Rule::in(['out', 'in', 'open', 'closed'])], 'q' => ['nullable', 'string', 'max:40']]));
        $ids = $this->access->workplaces($request->user())->pluck('id')->all();

        return view('tenant.hub.manifests', [
            'filters' => $filters, ...$this->places($request),
            'manifests' => Manifest::query()->visibleTo($request->user())->with(['from', 'to', 'trip.vehicle'])->withCount(['items', 'items as differences' => fn ($q) => $q->whereIn('result', ['missing', 'extra', 'damaged'])->whereNull('settlement')])
                ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('number', $v))
                ->when(! isset($filters['q']), fn ($q) => match ($filters['view'] ?? 'open') {
                    'out' => $q->whereIn('from_branch_id', $ids)->whereIn('status', ['draft', 'dispatched']),
                    'in' => $q->whereIn('to_branch_id', $ids)->whereIn('status', ['dispatched', 'receiving']),
                    'closed' => $q->where('status', 'closed'),
                    default => $q->where('status', '!=', 'closed'),
                })->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function storeManifest(Request $request): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string', 'size:26'], 'to' => ['required', 'string', 'size:26'], 'kind' => ['required', Rule::in(array_keys(Manifest::KINDS))]]);

        return redirect()->route('tenant.hub.manifests.show', $this->manifests->start($request->user(), $this->workplace($request, $data['from']), $this->branch($data['to']), $data['kind']));
    }

    public function manifest(Request $request, Manifest $manifest): View
    {
        $manifest->load(['from', 'to', 'trip.vehicle', 'trip.stops.branch', 'items.piece.shipment', 'items.bag', 'items.settler', 'dispatcher', 'receiver']);

        return view('tenant.hub.manifest', [
            'manifest' => $manifest, 'here' => $this->access->sees($request->user(), $manifest->from_branch_id), 'there' => $this->access->sees($request->user(), $manifest->to_branch_id),
            'trips' => $manifest->status === 'draft' ? Trip::query()->whereIn('status', ['planned', 'travelling'])->with('vehicle', 'stops.branch')->get()->filter(function (Trip $t) use ($manifest) {
                $from = $t->stops->firstWhere('branch_id', $manifest->from_branch_id);
                $to = $t->stops->firstWhere('branch_id', $manifest->to_branch_id);

                return $from && $to && $from->sequence < $to->sequence && $from->departed_at === null;
            }) : collect(),
            'vehicles' => Vehicle::query()->visibleTo($request->user())->where('is_active', true)->orderBy('registration')->get(), 'drivers' => $this->drivers($request),
        ]);
    }

    public function scanManifest(Request $request, Manifest $manifest): JsonResponse|RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:60']])['code'];
        $count = $this->manifests->add($request->user(), $manifest, $code);

        return $this->scanned($request, strtoupper(trim($code)), $count > 1 ? trans_choice('{1} 1 piece|[2,*] :count pieces', $count) : __('Added'));
    }

    public function unscanManifest(Request $request, Manifest $manifest, int $item): RedirectResponse
    {
        $this->manifests->remove($request->user(), $manifest, $manifest->items()->findOrFail($item));

        return back()->with('status', __('Taken off the manifest.'));
    }

    public function discardManifest(Request $request, Manifest $manifest): RedirectResponse
    {
        $this->manifests->discard($request->user(), $manifest);

        return redirect()->route('tenant.hub.manifests.index')->with('status', __('Manifest deleted.'));
    }

    /** With a planned trip, or a direct drive made on the spot. */
    public function dispatch(Request $request, Manifest $manifest): RedirectResponse
    {
        $data = $request->validate([
            'trip' => ['nullable', 'string', 'size:26'], 'vehicle' => ['nullable', 'required_without:trip', 'string', 'size:26'], 'driver' => ['nullable', 'string', 'size:26'],
            'driver_name' => ['nullable', 'string', 'max:120'], 'driver_phone' => ['nullable', 'string', 'max:40'], 'now' => ['nullable', 'boolean'],
        ], ['vehicle.required_without' => __('Choose a trip, or a vehicle.')]);
        $user = $request->user();

        DB::transaction(function () use ($data, $manifest, $user, $request) {
            $trip = ($data['trip'] ?? null) ? Trip::query()->where('ulid', $data['trip'])->firstOrFail() : $this->trips->plan($user, $this->vehicle($request, $data['vehicle']),
                [['branch' => $manifest->from_branch_id, 'at' => null], ['branch' => $manifest->to_branch_id, 'at' => null]], ['driver' => $this->driver($data['driver'] ?? null), 'driver_name' => $data['driver_name'] ?? null, 'driver_phone' => $data['driver_phone'] ?? null]);
            $this->manifests->putOn($manifest, $trip);

            if ($data['now'] ?? false) {
                $this->manifests->dispatch($user, $manifest->refresh());
            }
        });

        return back()->with('status', ($data['now'] ?? false) ? __('Manifest dispatched.') : __('Trip saved. The manifest leaves with it.'));
    }

    public function receiveManifest(Request $request, Manifest $manifest): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60'], 'seal' => ['nullable', Rule::in(['ok', 'broken'])], 'damaged' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:300'], 'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);
        $done = $this->manifests->receive($request->user(), $manifest, $data['code'], ['seal' => $data['seal'] ?? 'ok', 'damaged' => (bool) ($data['damaged'] ?? false), 'note' => $data['note'] ?? null, 'photo' => $data['photo'] ?? null]);
        $text = $done['result'] === 'broken' ? __('Seal broken: now scan each of its :count pieces.', ['count' => $done['count']]) : __(ManifestItem::RESULTS[$done['result']][0]).($done['count'] > 1 ? ' · '.trans_choice('{1} 1 piece|[2,*] :count pieces', $done['count']) : '');

        return $this->scanned($request, strtoupper(trim($data['code'])), $text, in_array($done['result'], ['received'], true) ? 'good' : 'warn');
    }

    public function finishManifest(Request $request, Manifest $manifest): RedirectResponse
    {
        $missing = $this->manifests->finishScan($request->user(), $manifest);

        return back()->with($missing ? 'error' : 'status', $missing ? trans_choice('{1} 1 piece is missing.|[2,*] :count pieces are missing.', $missing) : __('Everything is counted.'));
    }

    public function settle(Request $request, Manifest $manifest, int $item): RedirectResponse
    {
        $data = $request->validate(['how' => ['required', 'string', 'max:20'], 'note' => ['required', 'string', 'max:300']]);
        $this->manifests->settle($request->user(), $manifest, $manifest->items()->findOrFail($item), $data['how'], $data['note']);

        return back()->with('status', __('Difference settled.'));
    }

    public function photo(Manifest $manifest, int $item, TenantStorage $storage): StreamedResponse
    {
        return $storage->response($manifest->items()->with('photo')->findOrFail($item)->photo ?? abort(404));
    }

    public function printManifest(Manifest $manifest): View
    {
        return view('tenant.hub.print-manifest', ['manifest' => $manifest->load(['from', 'to', 'trip.vehicle', 'items.piece.shipment', 'items.bag', 'dispatcher'])]);
    }

    public function trips(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', Rule::in(['open', 'done'])]])['view'] ?? 'open';

        return view('tenant.hub.trips', [
            'view' => $view, ...$this->places($request), 'vehicles' => Vehicle::query()->visibleTo($request->user())->where('is_active', true)->orderBy('registration')->get(), 'drivers' => $this->drivers($request),
            'trips' => Trip::query()->visibleTo($request->user())->with(['vehicle', 'stops.branch'])->withCount('manifests')->whereIn('status', $view === 'open' ? ['planned', 'travelling'] : ['finished', 'cancelled'])->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function storeTrip(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vehicle' => ['required', 'string', 'size:26'], 'driver' => ['nullable', 'string', 'size:26'], 'driver_name' => ['nullable', 'string', 'max:120'], 'driver_phone' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:255'],
            'stops' => ['required', 'array', 'max:20'], 'stops.*.branch' => ['nullable', 'string', 'size:26'], 'stops.*.at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ]);
        $zone = $this->context->tenantOrFail()->timezone;
        $stops = array_values(array_map(fn ($s) => ['branch' => $this->branch($s['branch'])->id, 'at' => ($s['at'] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $s['at'], $zone)->utc() : null], array_filter($data['stops'], fn ($s) => filled($s['branch'] ?? null))));
        $trip = $this->trips->plan($request->user(), $this->vehicle($request, $data['vehicle']), $stops, ['driver' => $this->driver($data['driver'] ?? null), 'driver_name' => $data['driver_name'] ?? null, 'driver_phone' => $data['driver_phone'] ?? null, 'note' => $data['note'] ?? null]);

        return redirect()->route('tenant.hub.trips.show', $trip)->with('status', __('Trip planned.'));
    }

    public function trip(Request $request, Trip $trip): View
    {
        $trip->load(['vehicle', 'driver.user', 'stops.branch', 'manifests.from', 'manifests.to']);
        $trip->manifests->loadCount('items');

        return view('tenant.hub.trip', ['trip' => $trip, 'mine' => $trip->stops->filter(fn (TripStop $s) => $this->access->sees($request->user(), $s->branch_id))->modelKeys()]);
    }

    public function moveTrip(Request $request, Trip $trip, int $stop, string $step): RedirectResponse
    {
        $at = $trip->stops()->findOrFail($stop);
        $step === 'depart' ? $this->trips->depart($request->user(), $trip, $at, $this->manifests) : $this->trips->arrive($request->user(), $trip, $at);

        return back()->with('status', $step === 'depart' ? __('Departure saved.') : __('Arrival saved.'));
    }

    public function cancelTrip(Trip $trip): RedirectResponse
    {
        $this->trips->cancel($trip);

        return back()->with('status', __('Trip cancelled.'));
    }

    /** @return array<string, mixed> */
    private function places(Request $request): array
    {
        $title = fn (Branch $b) => [$b->ulid => $b->title()];

        return ['workplaces' => $this->access->workplaces($request->user())->mapWithKeys($title), 'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get()->mapWithKeys($title)];
    }

    /** @return Collection<string, string> */
    private function drivers(Request $request): Collection
    {
        return Rider::query()->visibleTo($request->user())->active()->with('user')->get()->mapWithKeys(fn (Rider $r) => [$r->ulid => $r->user->name])->toBase();
    }

    private function driver(?string $ulid): ?Rider
    {
        return $ulid ? Rider::query()->active()->with('user')->where('ulid', $ulid)->firstOrFail() : null;
    }

    private function vehicle(Request $request, string $ulid): Vehicle
    {
        return Vehicle::query()->visibleTo($request->user())->where('is_active', true)->where('ulid', $ulid)->first() ?? throw new DomainRuleViolation(__('Choose a vehicle that is in use.'));
    }

    private function branch(string $ulid): Branch
    {
        return Branch::query()->where('is_active', true)->where('ulid', $ulid)->first() ?? throw new DomainRuleViolation(__('Choose an open branch.'));
    }

    private function workplace(Request $request, string $ulid): Branch
    {
        return $this->access->workplaces($request->user())->firstWhere('ulid', $ulid) ?? throw new DomainRuleViolation(__('Choose a branch you work with.'));
    }

    private function scanned(Request $request, string $code, string $message, string $tone = 'good'): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['code' => $code, 'message' => $message, 'tone' => $tone]) : back()->with('status', "{$code}: {$message}");
    }
}
