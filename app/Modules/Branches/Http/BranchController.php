<?php

namespace App\Modules\Branches\Http;

use App\Core\Support\Period;
use App\Core\Support\Regions;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\BranchManager;
use App\Modules\Branches\Enums\BranchType;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\BranchPerformance;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\ShipmentFilters;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController
{
    public function __construct(private readonly BranchManager $branches, private readonly TenantContext $context) {}

    public function index(Request $request, Entitlements $entitlements): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'type' => ['nullable', Rule::enum(BranchType::class)], 'state' => ['nullable', Rule::in(['open', 'closed'])]]);
        $tenant = $this->context->tenantOrFail();

        return view('tenant.branches.index', [
            'branches' => Branch::query()->visibleTo($request->user())->with(['parent', 'manager'])->withCount('staff')
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereAny(['name', 'code', 'city'], 'like', '%'.addcslashes($term, '%_\\').'%'))
                ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
                ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('is_active', $v === 'open'))
                ->orderByDesc('is_active')->orderBy('name')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'used' => $entitlements->usage($tenant, 'branches'), 'limit' => $entitlements->value($tenant, 'branches'),
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request, new Branch(['country' => $this->context->tenantOrFail()->country]));
    }

    public function store(Request $request): RedirectResponse
    {
        $branch = $this->branches->create($request->user(), ...$this->validated($request, null));

        return redirect()->route('tenant.branches.show', $branch)->with('status', __(':name added.', ['name' => $branch->name]));
    }

    public function show(Request $request, Branch $branch): View
    {
        $this->authorizeSight($request, $branch);
        /** @var User $user */
        $user = $request->user();
        $tab = $request->validate(['tab' => ['nullable', Rule::in(['current', 'incoming', 'outgoing'])]])['tab'] ?? 'current';
        $of = fn (string $place) => ShipmentFilters::query(['branch' => $branch->ulid, 'place' => $place], $user)->whereNull('closed_at');

        return view('tenant.branches.show', [
            'branch' => $branch->load(['parent', 'manager', 'coverage', 'staff.roles']),
            'riders' => $user->hasPermission('riders.view') ? Rider::query()->active()->where('branch_id', $branch->id)->with(['user', 'duty', 'vehicle'])->get()->sortBy('user.name') : null,
            'tab' => $tab,
            'counts' => array_map(fn ($place) => $of($place)->count(), ['current' => 'current', 'incoming' => 'incoming', 'outgoing' => 'outgoing']),
            'shipments' => $user->hasPermission('shipments.view') ? $of($tab)->with(['origin', 'destination'])->orderBy('status_changed_at')->simplePaginate(25)->withQueryString() : null,
            'month' => (new BranchPerformance)->page(new ReportFilters($user, Period::lastDays(30), ['branch' => $branch->ulid]), 1, 1)[0],
        ]);
    }

    public function edit(Request $request, Branch $branch): View
    {
        $this->authorizeSight($request, $branch);

        return $this->form($request, $branch->load('coverage'));
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeSight($request, $branch);
        $this->branches->update($request->user(), $branch, ...$this->validated($request, $branch));

        return redirect()->route('tenant.branches.show', $branch)->with('status', __(':name saved.', ['name' => $branch->name]));
    }

    public function active(Request $request, Branch $branch): RedirectResponse
    {
        $this->authorizeSight($request, $branch);
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->branches->setActive($branch, $active);

        return back()->with('status', $active ? __(':name is open again.', ['name' => $branch->name]) : __(':name is closed.', ['name' => $branch->name]));
    }

    private function authorizeSight(Request $request, Branch $branch): void
    {
        abort_unless(Branch::query()->visibleTo($request->user())->whereKey($branch->id)->exists(), 404);
    }

    private function form(Request $request, Branch $branch): View
    {
        return view('tenant.branches.form', [
            'branch' => $branch,
            'types' => BranchType::options(),
            'countries' => Regions::countries(),
            'parents' => Branch::query()->visibleTo($request->user())->when($branch->exists, fn ($q) => $q->whereKeyNot($branch->id))->orderBy('name')->get()->mapWithKeys(fn (Branch $b) => [$b->ulid => $b->title()]),
            'managers' => User::query()->staff()->where('is_active', true)->orderBy('name')->pluck('name', 'ulid'),
        ]);
    }

    /** @return array{data: array<string, mixed>, coverage: list<array<string, mixed>>} */
    private function validated(Request $request, ?Branch $branch): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $country = Rule::in(array_keys(Regions::countries()));
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{2,12}\z/', Rule::unique('branches')->ignore($branch?->id)->where('tenant_id', $this->context->idOrFail())],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::enum(BranchType::class)],
            'parent' => ['nullable', 'string', 'size:26'],
            'manager' => ['nullable', 'string', 'size:26'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
            'line1' => ['required', 'string', 'max:191'],
            'line2' => ['nullable', 'string', 'max:191'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['required', $country],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'hours' => ['nullable', 'array'],
            'hours.*.open' => ['nullable', 'date_format:H:i', 'required_with:hours.*.close'],
            'hours.*.close' => ['nullable', 'date_format:H:i', 'required_with:hours.*.open', 'after:hours.*.open'],
            'coverage' => ['nullable', 'array', 'max:300'],
            'coverage.*.country' => ['required', $country],
            'coverage.*.city' => ['required', 'string', 'max:120'],
            'coverage.*.postal_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9 -]+\z/'],
            'coverage.*.pickup' => ['nullable', 'boolean'],
            'coverage.*.delivery' => ['nullable', 'boolean'],
        ], ['code.regex' => __('Use 2 to 12 letters and digits.')], ['line1' => __('address'), 'coverage.*.city' => __('city'), 'hours.*.close' => __('closing time'), 'hours.*.open' => __('opening time')]);

        $hours = [];

        foreach (array_keys(Branch::WEEKDAYS) as $day) {
            $open = $data['hours'][$day]['open'] ?? null;
            $hours[$day] = $open ? [$open, $data['hours'][$day]['close']] : null;
        }

        return [
            'data' => [
                ...collect($data)->except(['parent', 'manager', 'hours', 'coverage'])->all(),
                'parent_id' => ($data['parent'] ?? null) ? Branch::query()->where('ulid', $data['parent'])->firstOrFail()->id : null,
                'manager_id' => ($data['manager'] ?? null) ? User::query()->staff()->where('ulid', $data['manager'])->firstOrFail()->id : null,
                'opening_hours' => array_filter($hours) ? $hours : null,
            ],
            'coverage' => array_values(array_map(fn ($c) => [
                'country' => $c['country'], 'city' => trim($c['city']), 'postal_prefix' => $c['postal_prefix'] ?? null,
                'pickup' => (bool) ($c['pickup'] ?? false), 'delivery' => (bool) ($c['delivery'] ?? false),
            ], $data['coverage'] ?? [])),
        ];
    }
}
