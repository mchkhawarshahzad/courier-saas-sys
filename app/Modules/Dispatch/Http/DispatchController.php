<?php

namespace App\Modules\Dispatch\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Branches\BranchAccess;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Dispatch\Planner;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DispatchController
{
    /** Rows on one page of the board: as many as one person can check at a glance. */
    private const ROWS = 60;

    public const KINDS = ['delivery' => 'Deliveries', 'pickup' => 'Pickups', 'return' => 'Returns to senders'];

    public function __construct(private readonly Dispatcher $dispatcher, private readonly TenantContext $context, private readonly BranchAccess $access) {}

    public function board(Request $request, Planner $planner, StatusMachine $machine): View
    {
        $user = $request->user();
        $today = now($this->context->tenantOrFail()->timezone)->toDateString();
        $data = $request->validate(['kind' => ['nullable', Rule::in(array_keys(self::KINDS))], 'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today], 'branch' => ['nullable', 'string', 'max:26'], 'propose' => ['nullable', 'boolean']]);
        $kind = $data['kind'] ?? 'delivery';
        $date = $data['date'] ?? $today;
        $branches = $this->access->workplaces($user);
        $branch = $branches->firstWhere('ulid', $data['branch'] ?? '');
        $of = fn (string $kind) => $this->dispatcher->waiting($user, $kind)->when($branch, fn ($q) => $q->where($kind === 'pickup' ? 'origin_branch_id' : 'current_branch_id', $branch->id));
        $shipments = $of($kind)->with(['service', 'merchant', 'origin'])
            // Parcels the receiver wants on a later day wait for that day.
            ->when($kind === 'delivery', fn ($q) => $q->where(fn ($q) => $q->whereNull('delivery_date')->orWhere('delivery_date', '<=', $date)))
            ->when($kind === 'pickup', fn ($q) => $q->where(fn ($q) => $q->whereNull('pickup_date')->orWhere('pickup_date', '<=', $date)))
            ->orderByDesc('is_priority')->orderByRaw('delivery_window IS NULL')->orderBy('delivery_window')->orderBy('id')->limit(self::ROWS + 1)->get();

        return view('tenant.dispatch.board', [
            'kind' => $kind, 'date' => $date, 'today' => $today, 'branch' => $branch, 'branches' => $branches, 'more' => $shipments->count() > self::ROWS,
            'shipments' => $shipments = $shipments->take(self::ROWS), 'statuses' => $machine->statuses(),
            'counts' => array_map(fn ($k) => $of($k)->count(), array_combine(array_keys(self::KINDS), array_keys(self::KINDS))),
            'plan' => ($data['propose'] ?? false) ? $planner->propose($shipments->toBase(), $date, $kind) : null,
            'requests' => $kind === 'pickup' ? RunController::openPickups($request) : collect(),
            'riders' => Rider::query()->visibleTo($user)->active()->with(['user.roles.permissions', 'vehicle', 'duty', 'branch'])->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->orderBy('branch_id')->orderBy('id')->get()->filter(fn (Rider $r) => $r->may($kind))->values(),
            'late' => RunStop::query()->visibleTo($user)->whereIn('status', ['assigned', 'loaded'])->whereColumn('arrives_at', '>', 'must_by')->whereHas('run', fn ($q) => $q->where('status', 'started')->when($branch, fn ($q) => $q->where('branch_id', $branch->id)))->with(['run.rider.user', 'shipment', 'request.address'])->orderBy('must_by')->limit(20)->get(),
            'runs' => Run::query()->visibleTo($user)->whereDate('date', $date)->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->with(['rider.user', 'rider.duty', 'vehicle'])
                ->withCount(['stops as total' => fn ($q) => $q->where('status', '!=', 'dropped'), 'stops as done' => fn ($q) => $q->where('status', 'done'), 'stops as failed' => fn ($q) => $q->where('status', 'failed')])->orderBy('status')->orderBy('id')->get(),
        ]);
    }

    /** Each row names its rider, so the same form confirms a proposal and a choice by hand. */
    public function assign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'rider' => ['nullable', 'array', 'max:200'], 'rider.*' => ['nullable', 'string', 'size:26'], 'request' => ['nullable', 'array', 'max:100'], 'request.*' => ['nullable', 'string', 'size:26'],
            'pick' => ['nullable', 'array', 'max:200'], 'pick.*' => ['string', 'size:26'], 'all' => ['nullable', 'string', 'size:26'], 'overload' => ['nullable', 'boolean'],
        ]);
        $chosen = array_filter($data['rider'] ?? []);

        // The rider chosen for all ticked rows wins over the one in the row.
        if ($data['all'] ?? null) {
            $chosen = array_fill_keys($data['pick'] ?? [], $data['all']) + $chosen;
        }

        $requests = array_filter($data['request'] ?? []);
        $riders = Rider::query()->visibleTo($request->user())->whereIn('ulid', [...$chosen, ...$requests])->get()->keyBy('ulid');

        if ($riders->isEmpty()) {
            throw new DomainRuleViolation(__('Choose a rider for at least one row.'));
        }

        DB::transaction(function () use ($riders, $chosen, $requests, $data, $request) {
            foreach ($riders as $ulid => $rider) {
                $this->dispatcher->assign($request->user(), $rider, $data['date'], array_map(strval(...), array_keys($chosen, $ulid, true)), array_map(strval(...), array_keys($requests, $ulid, true)), (bool) ($data['overload'] ?? false));
            }
        });
        $n = count($chosen) + count($requests);

        return redirect()->route('tenant.dispatch', $request->only(['kind', 'branch', 'date']))->with('status', trans_choice('{1} 1 stop assigned.|[2,*] :count stops assigned.', $n));
    }

    public function map(Request $request): View
    {
        return view('tenant.dispatch.map', ['tiles' => config('platform.map_tiles'), 'branches' => $this->access->workplaces($request->user())->whereNotNull('latitude')->map(fn ($b) => ['name' => $b->name, 'at' => [(float) $b->latitude, (float) $b->longitude]])->values()]);
    }

    /** What the live map and the lists beside it show, always for the branches of whoever asks. */
    public function positions(Request $request): JsonResponse
    {
        $riders = Rider::query()->visibleTo($request->user())->active()->with(['user', 'duty', 'branch', 'runs' => fn ($q) => $q->where('status', 'started')->withCount(['stops as total' => fn ($q) => $q->where('status', '!=', 'dropped'), 'stops as closed' => fn ($q) => $q->whereIn('status', ['done', 'failed'])])->with(['stops' => fn ($q) => $q->whereIn('status', ['assigned', 'loaded'])->with('shipment', 'request.address')])])->orderBy('id')->get();

        return response()->json(['at' => now()->toIso8601String(), 'riders' => $riders->filter(fn (Rider $r) => $r->duty !== null || $r->runs->isNotEmpty())->map(function (Rider $r) {
            $run = $r->runs->first();
            $next = $run?->stops->first();

            return [
                'id' => $r->ulid, 'name' => $r->user->name, 'phone' => $r->user->phone, 'branch' => $r->branch->name, 'state' => $r->availability(), 'state_label' => __(Rider::AVAILABILITY[$r->availability()][0]),
                'at' => $r->last_latitude === null ? null : [(float) $r->last_latitude, (float) $r->last_longitude], 'seen' => $r->last_seen_at?->diffForHumans(), 'old' => $r->last_seen_at === null || $r->last_seen_at->lt(now()->subMinutes(30)),
                'url' => $run ? route('tenant.runs.show', $run) : route('tenant.riders.show', $r), 'progress' => $run ? [(int) $run->getAttribute('closed'), (int) $run->getAttribute('total')] : null,
                'next' => $next ? implode(', ', array_filter([$next->place()['name'], $next->place()['lines'][count($next->place()['lines']) > 1 ? 1 : 0] ?? null])) : null,
                'stops' => $run ? $run->stops->map(fn ($s) => $s->place()['position'])->filter()->values() : [],
            ];
        })->values()]);
    }

    public function settings(Request $request): View
    {
        return view('tenant.dispatch.settings', [
            'settings' => DeliverySettings::current(), 'branches' => $this->access->workplaces($request->user()),
            'zones' => Zone::query()->visibleTo($request->user())->with('branch')->withCount('riders')->orderByDesc('is_active')->orderBy('branch_id')->orderBy('name')->get(),
        ]);
    }

    public function saveSettings(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['max_attempts' => ['required', 'integer', 'between:1,10'], 'max_stops' => ['required', 'integer', 'between:1,300'],
            'speed_kmh' => ['required', 'integer', 'between:5,120'], 'stop_minutes' => ['required', 'integer', 'between:1,120'], 'starts_at' => ['required', 'date_format:H:i'], 'router_url' => ['nullable', 'string', 'max:255', 'url']] + array_fill_keys(array_map(fn ($p) => "needs_{$p}", DeliverySettings::PROOFS), ['nullable', 'boolean']));
        $settings = DeliverySettings::current();

        foreach (DeliverySettings::PROOFS as $proof) {
            $data["needs_{$proof}"] = (bool) ($data["needs_{$proof}"] ?? false);
        }

        blank($data['router_url'] ?? null) ?: PublicAddress::check($data['router_url']);
        $settings->update($data);
        $audit->recordChanges('dispatch.settings', 'Changed the delivery rules', $settings);

        return back()->with('status', __('Delivery rules saved.'));
    }

    public function zone(Request $request, ?Zone $zone = null): View
    {
        return view('tenant.dispatch.zone', ['zone' => $zone ?? new Zone, 'branches' => $this->access->workplaces($request->user()), 'tiles' => config('platform.map_tiles')]);
    }

    public function saveZone(Request $request, AuditLogger $audit, ?Zone $zone = null): RedirectResponse
    {
        $branch = $this->access->workplaces($request->user())->firstWhere('ulid', $request->input('branch')) ?? throw new DomainRuleViolation(__('Choose a branch you work with.'));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('delivery_zones')->ignore($zone?->id)->where('tenant_id', $this->context->idOrFail())->where('branch_id', $branch->id)],
            'cities' => ['nullable', 'string', 'max:2000'], 'postal_codes' => ['nullable', 'string', 'max:4000'], 'polygon' => ['nullable', 'json', 'max:20000'], 'is_active' => ['nullable', 'boolean'],
        ]);
        $list = fn (?string $text) => array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\n,;]+/', (string) $text) ?: []))));
        $polygon = array_values(json_decode($data['polygon'] ?? '[]', true) ?: []);
        validator(['polygon' => $polygon], ['polygon' => ['array', 'max:200'], 'polygon.*' => ['array', 'size:2'], 'polygon.*.0' => ['numeric', 'between:-90,90'], 'polygon.*.1' => ['numeric', 'between:-180,180']])->validate();
        $values = ['name' => $data['name'], 'branch_id' => $branch->id, 'cities' => $list($data['cities'] ?? null), 'postal_codes' => $list(mb_strtoupper($data['postal_codes'] ?? '')), 'polygon' => count($polygon) > 2 ? $polygon : null, 'is_active' => $zone === null || (bool) ($data['is_active'] ?? false)];

        if ($values['cities'] === [] && $values['postal_codes'] === [] && $values['polygon'] === null) {
            throw new DomainRuleViolation(__('Name a city or postcode, or draw the area on the map.'));
        }

        if ($zone && $zone->branch_id !== $branch->id && $zone->riders()->exists()) {
            throw new DomainRuleViolation(__('Riders of :branch work in this area. Take it from them first.', ['branch' => $zone->branch->name]));
        }

        $zone ? $zone->update($values) : $zone = Zone::create($values);
        $audit->recordChanges('zone.saved', "Saved the delivery area {$zone->name}", $zone);
        OperationsChanged::announce('zones');

        return redirect()->route('tenant.dispatch.settings')->with('status', __(':name saved.', ['name' => $zone->name]));
    }
}
