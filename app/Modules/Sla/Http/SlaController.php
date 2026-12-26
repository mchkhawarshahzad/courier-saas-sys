<?php

namespace App\Modules\Sla\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Support\Regions;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Sla\Models\ShipmentSla;
use App\Modules\Sla\Models\SlaPolicy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Promises of service: the rules, and the parcels that are about to miss one or have. */
class SlaController
{
    private const VIEWS = ['soon' => 'Due in 12 hours', 'late' => 'Missed and still open', 'missed' => 'Missed in the last 30 days'];

    public function index(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', Rule::in(array_keys(self::VIEWS))]])['view'] ?? 'soon';
        $of = fn (string $view) => ShipmentSla::query()->whereHas('shipment', fn ($q) => $q->visibleTo($request->user()))->when($view === 'soon', fn ($q) => $q->where('state', 'running')->whereNull('breached_at')->whereBetween('due_at', [now(), now()->addHours(12)]))
            ->when($view === 'late', fn ($q) => $q->open()->where(fn ($q) => $q->whereNotNull('breached_at')->orWhere(fn ($q) => $q->where('state', 'running')->where('due_at', '<', now()))))->when($view === 'missed', fn ($q) => $q->where('state', 'missed')->where('ended_at', '>', now()->subDays(30)));

        return view('tenant.sla.index', [
            'view' => $view, 'views' => self::VIEWS, 'counts' => array_map(fn ($v) => $of($v)->count(), array_combine(array_keys(self::VIEWS), array_keys(self::VIEWS))),
            'rows' => $of($view)->with('shipment.merchant', 'shipment.destination', 'policy')->orderBy('due_at')->orderBy('id')->paginate(30)->withQueryString(),
        ]);
    }

    public function policies(): View
    {
        return view('tenant.sla.policies', ['policies' => SlaPolicy::query()->with('service', 'merchant')->orderByDesc('is_active')->orderBy('kind')->orderBy('name')->get()]);
    }

    public function form(?SlaPolicy $policy = null): View
    {
        return view('tenant.sla.form', [
            'p' => $policy ?? new SlaPolicy(['skip_holds' => true, 'skip_closed_days' => true, 'is_active' => true, 'starts' => 'received', 'kind' => 'delivery']), 'services' => ServiceType::query()->orderBy('name')->pluck('name', 'ulid'), 'countries' => Regions::countries(),
            'merchants' => Merchant::query()->orderBy('business_name')->limit(500)->pluck('business_name', 'ulid'),
        ]);
    }

    public function save(Request $request, AuditLogger $audit, ?SlaPolicy $policy = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'kind' => ['required', Rule::in(array_keys(SlaPolicy::KINDS))], 'starts' => ['required', Rule::in(array_keys(SlaPolicy::STARTS))], 'hours' => ['required', 'integer', 'between:1,2000'],
            'service' => ['nullable', 'string', 'size:26'], 'merchant' => ['nullable', 'string', 'size:26'], 'from_country' => ['nullable', Rule::in(array_keys(Regions::countries()))], 'to_country' => ['nullable', Rule::in(array_keys(Regions::countries()))],
            'skip_holds' => ['nullable', 'boolean'], 'skip_closed_days' => ['nullable', 'boolean'], 'is_active' => ['nullable', 'boolean'],
        ]);
        $values = [
            ...collect($data)->only('name', 'kind', 'starts', 'hours')->all(), 'from_country' => $data['from_country'] ?? null, 'to_country' => $data['to_country'] ?? null,
            'service_type_id' => filled($data['service'] ?? null) ? ServiceType::query()->where('ulid', $data['service'])->firstOrFail()->id : null, 'merchant_id' => filled($data['merchant'] ?? null) ? Merchant::query()->where('ulid', $data['merchant'])->firstOrFail()->id : null,
            ...array_map(fn ($k) => (bool) ($data[$k] ?? false), ['skip_holds' => 'skip_holds', 'skip_closed_days' => 'skip_closed_days', 'is_active' => 'is_active']),
        ];
        $policy ? $policy->update($values) : $policy = SlaPolicy::create($values);
        $audit->recordChanges('sla.saved', "Saved the promise {$policy->name}", $policy);

        return redirect()->route('tenant.sla.policies')->with('status', __('Saved. It counts for parcels booked from now on.'));
    }
}
