<?php

namespace App\Modules\Riders\Http;

use App\Core\Support\Period;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\BranchAccess;
use App\Modules\Dispatch\Models\Zone;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\RiderPerformance;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\Models\RiderShift;
use App\Modules\Riders\Models\Vehicle;
use App\Modules\Riders\RiderManager;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RiderController
{
    public function __construct(private readonly RiderManager $riders, private readonly BranchAccess $access, private readonly TenantContext $context, private readonly Entitlements $entitlements) {}

    public function index(Request $request, Entitlements $entitlements): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'branch' => ['nullable', 'string', 'max:26'], 'state' => ['nullable', Rule::in(['active', 'inactive'])]]);
        $tenant = $this->context->tenantOrFail();

        return view('tenant.riders.index', [
            'riders' => Rider::query()->visibleTo($request->user())->with(['user.roles', 'branch', 'vehicle', 'duty', 'runs' => fn ($q) => $q->where('status', '!=', 'finished')->withCount(['stops as open' => fn ($q) => $q->whereIn('status', ['assigned', 'loaded'])])])
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('employee_code', $term)->orWhereHas('user', fn ($q) => $q->whereAny(['name', 'phone', 'email'], 'like', '%'.addcslashes($term, '%_\\').'%'))))
                ->when($filters['branch'] ?? null, fn ($q, $v) => $q->whereHas('branch', fn ($q) => $q->where('ulid', $v)))
                ->when($filters['state'] ?? null, fn ($q, $v) => $q->whereHas('user', fn ($q) => $q->where('is_active', $v === 'active')))
                ->orderBy('id')->paginate(25)->withQueryString(),
            'filters' => array_filter($filters), 'branches' => $this->access->workplaces($request->user()),
            'used' => $entitlements->usage($tenant, 'riders'), 'limit' => $entitlements->value($tenant, 'riders'),
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request, new Rider);
    }

    public function store(Request $request): RedirectResponse
    {
        $rider = $this->riders->create($request->user(), ...$this->validated($request, null));

        return redirect()->route('tenant.riders.show', $rider)->with('status', __('Rider added. An invitation is on its way to :email.', ['email' => $rider->user->email]));
    }

    public function show(Request $request, Rider $rider): View
    {
        $today = now($this->context->tenantOrFail()->timezone)->startOfDay();
        $month = Period::lastDays(30);

        return view('tenant.riders.show', [
            'rider' => $rider->load(['user.roles', 'branch', 'vehicle', 'zones', 'duty']),
            'upcoming' => $rider->shifts()->where('ends_at', '>=', $today->utc())->limit(20)->get(),
            'past' => $rider->shifts()->reorder()->where('ends_at', '<', $today->utc())->orderByDesc('starts_at')->limit(14)->get(),
            'runs' => $rider->runs()->reorder()->with('branch')->withCount(['stops', 'stops as done' => fn ($q) => $q->where('status', 'done')])->orderByDesc('date')->orderByDesc('id')->limit(10)->get(),
            'phones' => RiderDevice::query()->signedIn()->where('user_id', $rider->user_id)->orderByDesc('last_seen_at')->get(), 'app' => $this->entitlements->allows($this->context->tenantOrFail(), 'mobile_app'),
            'month' => (new RiderPerformance)->page(new ReportFilters($request->user(), $month, ['rider' => $rider->ulid]), 1, 1)[0] ?? null,
        ]);
    }

    public function edit(Request $request, Rider $rider): View
    {
        return $this->form($request, $rider->load('user.roles', 'zones'));
    }

    public function update(Request $request, Rider $rider): RedirectResponse
    {
        $this->riders->update($request->user(), $rider, ...$this->validated($request, $rider));

        return redirect()->route('tenant.riders.show', $rider)->with('status', __(':name saved.', ['name' => $rider->user->name]));
    }

    public function active(Request $request, Rider $rider): RedirectResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->riders->setActive($rider, $active);

        return back()->with('status', $active ? __(':name can sign in again.', ['name' => $rider->user->name]) : __(':name is deactivated.', ['name' => $rider->user->name]));
    }

    public function invite(Rider $rider): RedirectResponse
    {
        $this->riders->resend($rider);

        return back()->with('status', __('Invitation sent again.'));
    }

    /** One shift, or the same hours on several days. */
    public function plan(Request $request, Rider $rider): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'start' => ['required', 'date_format:H:i'], 'end' => ['required', 'date_format:H:i', 'different:start'], 'days' => ['nullable', 'array'], 'days.*' => ['integer', 'between:1,7'],
        ]);
        $zone = $this->context->tenantOrFail()->timezone;
        $day = Carbon::createFromFormat('Y-m-d', $data['from'], $zone)->startOfDay();
        $last = Carbon::createFromFormat('Y-m-d', $data['until'] ?? $data['from'], $zone)->startOfDay()->min($day->copy()->addDays(60));
        $days = array_map(intval(...), $data['days'] ?? []);
        $count = DB::transaction(function () use ($day, $last, $days, $data, $rider) {
            $count = 0;

            for (; $day->lessThanOrEqualTo($last); $day->addDay()) {
                if ($days === [] || in_array($day->dayOfWeekIso, $days, true)) {
                    $from = $day->copy()->setTimeFromTimeString($data['start']);
                    $until = $day->copy()->setTimeFromTimeString($data['end']);
                    $this->riders->plan($rider, $from->utc(), ($until->lessThan($from) ? $until->addDay() : $until)->utc());
                    $count++;
                }
            }

            return $count;
        });

        return back()->with($count ? 'status' : 'error', $count ? trans_choice('{1} Shift planned.|[2,*] :count shifts planned.', $count) : __('No day between these dates matches.'));
    }

    public function cancelShift(Rider $rider, string $shift): RedirectResponse
    {
        $this->riders->cancel($rider->shifts()->where('ulid', $shift)->firstOrFail());

        return back()->with('status', __('Shift removed.'));
    }

    /** For riders who report at the desk instead of on a phone. */
    public function duty(Request $request, Rider $rider): RedirectResponse
    {
        match ($request->validate(['to' => ['required', Rule::in(['in', 'out', 'break', 'back'])]])['to']) {
            'in' => $this->riders->checkIn($rider),
            'out' => $this->riders->checkOut($rider),
            'break' => $this->riders->setBreak($rider, true),
            default => $this->riders->setBreak($rider, false),
        };

        return back()->with('status', __('Attendance saved.'));
    }

    /** Who was planned and who came, for one day. */
    public function attendance(Request $request): View
    {
        $zone = $this->context->tenantOrFail()->timezone;
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? now($zone)->toDateString();
        [$from, $until] = Period::between($date, $date)->range();

        return view('tenant.riders.attendance', [
            'date' => $date,
            'shifts' => RiderShift::query()->whereHas('rider', fn ($q) => $q->visibleTo($request->user()))->with(['rider.user', 'rider.branch'])->where('starts_at', '>=', $from)->where('starts_at', '<', $until)->orderBy('starts_at')->orderBy('id')->get(),
        ]);
    }

    private function form(Request $request, Rider $rider): View
    {
        $user = $request->user();

        return view('tenant.riders.form', [
            'currency' => $this->context->tenantOrFail()->currency, 'rider' => $rider, 'branches' => $this->access->workplaces($user),
            'vehicles' => Vehicle::query()->visibleTo($user)->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $rider->vehicle_id))->orderBy('registration')->get(),
            'zones' => Zone::query()->visibleTo($user)->with('branch')->where('is_active', true)->orderBy('branch_id')->orderBy('name')->get()->groupBy(fn (Zone $z) => $z->branch->title()),
        ]);
    }

    /** @return array{person: array<string, mixed>, details: array<string, mixed>, work: list<string>, zones: list<string>} */
    private function validated(Request $request, ?Rider $rider): array
    {
        $tenant = $this->context->idOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('users')->ignore($rider?->user_id)->where('tenant_id', $tenant)->where('type', UserType::Rider->value)],
            'phone' => ['required', 'string', 'max:40'],
            'employee_code' => ['nullable', 'string', 'max:30', Rule::unique('riders')->ignore($rider?->id)->where('tenant_id', $tenant)],
            'branch' => ['required', 'string', 'size:26'], 'vehicle' => ['nullable', 'string', 'size:26'],
            'licence_no' => ['nullable', 'string', 'max:40'], 'licence_expires_on' => ['nullable', 'date_format:Y-m-d'],
            ...($request->user()->hasPermission('finance.view') ? ['pay_per_delivery' => ['sometimes', 'required', 'decimal:0,4', 'min:0', 'max:99999999'], 'pay_per_pickup' => ['sometimes', 'required', 'decimal:0,4', 'min:0', 'max:99999999']] : []),
            'work' => ['required', 'array', 'min:1'], 'work.*' => [Rule::in(array_keys(RiderManager::WORK))], 'zones' => ['nullable', 'array'], 'zones.*' => ['string', 'size:26'],
        ], ['work.required' => __('Choose whether the rider collects, delivers or both.')]);

        return [
            'person' => ['name' => $data['name'], 'email' => mb_strtolower($data['email']), 'phone' => $data['phone']],
            'details' => [...array_intersect_key($data, ['pay_per_delivery' => 1, 'pay_per_pickup' => 1]), 'employee_code' => $data['employee_code'] ?? null, 'branch' => $data['branch'], 'vehicle' => $data['vehicle'] ?? null, 'licence_no' => $data['licence_no'] ?? null, 'licence_expires_on' => $data['licence_expires_on'] ?? null],
            'work' => array_values($data['work']), 'zones' => array_values($data['zones'] ?? []),
        ];
    }
}
