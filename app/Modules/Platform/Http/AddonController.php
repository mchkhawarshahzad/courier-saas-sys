<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\AddonCost;
use App\Modules\Billing\Models\AddonPrice;
use App\Modules\Billing\Models\PlatformInvoiceLine;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Carriers\CarrierCatalogue;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AddonController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        return view('platform.addons.index', ['addons' => Addon::query()->with('prices')->withCount(['holders as active_count' => fn ($q) => $q->where('status', 'active')])->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function create(): View
    {
        return $this->form(new Addon(['kind' => 'feature', 'is_active' => true, 'is_public' => true, 'sort_order' => 0]));
    }

    public function store(Request $request): RedirectResponse
    {
        $addon = $this->save($request, new Addon);

        return to_route('platform.addons.edit', $addon)->with('status', "{$addon->name} is created.");
    }

    public function edit(Addon $addon): View
    {
        return $this->form($addon->load(['prices', 'costs']));
    }

    public function update(Request $request, Addon $addon): RedirectResponse
    {
        $this->save($request, $addon);

        return back()->with('status', 'Add-on saved. Companies that have it keep the price they agreed.');
    }

    public function destroy(Addon $addon): RedirectResponse
    {
        if (TenantAddon::query()->where('addon_id', $addon->id)->exists() || PlatformInvoiceLine::query()->where('addon_id', $addon->id)->exists() || DB::table('plan_addons')->where('addon_id', $addon->id)->exists()) {
            throw new DomainRuleViolation('Companies or plans have used this add-on. Switch it off instead, so that their history stays.');
        }

        $this->audit->record('addon.deleted', "Deleted the add-on {$addon->name}", $addon);
        $addon->delete();

        return to_route('platform.addons.index')->with('status', 'Add-on deleted.');
    }

    /** What the provider asks. A new price from a day on leaves the days before as they were. */
    public function cost(Request $request, Addon $addon): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:80'], 'basis' => ['required', Rule::in(array_keys(AddonCost::BASES))], 'currency' => ['required', Rule::in(config('platform.currencies'))],
            'amount' => ['required', InvoiceController::AMOUNT], 'effective_from' => ['required', 'date_format:Y-m-d'],
        ]);
        $key = ['addon_id' => $addon->id, 'provider' => $data['provider'], 'basis' => $data['basis'], 'effective_from' => $data['effective_from']];
        AddonCost::query()->updateOrCreate($key, ['currency' => $data['currency'], 'amount' => $data['amount']]);
        $this->audit->record('addon.cost_set', "Set the cost of {$addon->name}", $addon, [], $data);

        return back()->with('status', 'Cost saved. It counts from the next time costs are worked out, tonight.');
    }

    private function form(Addon $addon): View
    {
        return view('platform.addons.form', ['addon' => $addon, 'features' => FeatureCatalogue::all(), 'carriers' => array_keys(CarrierCatalogue::ALL), 'used' => $addon->exists && $addon->holders()->exists()]);
    }

    private function save(Request $request, Addon $addon): Addon
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(Addon::KINDS))]])['kind'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('addons')->ignore($addon->id)], 'description' => ['nullable', 'string', 'max:500'], 'sort_order' => ['required', 'integer', 'between:0,1000'],
            'feature_key' => [Rule::excludeIf($kind !== 'feature'), 'required', Rule::in(FeatureCatalogue::keys())], 'feature_value' => [Rule::excludeIf($kind !== 'feature'), 'nullable', 'integer', 'between:1,1000000000'],
            'metered_key' => [Rule::excludeIf($kind !== 'metered'), 'required', Rule::in(array_keys(Addon::METERED))], 'monthly_cap' => [Rule::excludeIf($kind !== 'metered'), 'nullable', 'integer', 'between:1,1000000000'],
            'carrier' => [Rule::excludeIf($kind !== 'carrier'), 'required', Rule::in(array_keys(CarrierCatalogue::ALL))],
            'credits' => [Rule::excludeIf($kind !== 'credits'), 'required', 'integer', 'between:1,10000000'], 'validity_days' => [Rule::excludeIf($kind !== 'credits'), 'nullable', 'integer', 'between:1,3650'],
            'prices' => ['nullable', 'array', 'max:80'], 'prices.*.currency' => ['required', Rule::in(config('platform.currencies'))], 'prices.*.price_type' => ['required', Rule::in(array_keys(AddonPrice::TYPES))], 'prices.*.amount' => ['required', InvoiceController::AMOUNT],
        ], ['prices.*.amount.regex' => 'Enter an amount such as 49 or 49.50.'], ['prices.*.amount' => 'amount', 'feature_key' => 'feature', 'metered_key' => 'limit']);
        $prices = array_values($data['prices'] ?? []);
        $pairs = array_map(fn (array $p) => $p['currency'].$p['price_type'], $prices);
        $types = array_unique(array_column($prices, 'price_type'));
        $wrong = match (true) {
            count($pairs) !== count(array_unique($pairs)) => 'Each currency can have one price of each kind.',
            $kind === 'metered' && $types !== ['usage'] && $types !== [] => 'Pay per use has prices per use only.',
            $kind === 'credits' && array_intersect($types, ['usage']) !== [] => 'Credits are paid in advance, so they have no price per use.',
            in_array($kind, ['feature', 'service'], true) && in_array('usage', $types, true) => 'Only carriers and pay per use have a price per use.',
            default => null,
        };

        if ($wrong) {
            throw ValidationException::withMessages(['prices' => $wrong]);
        }

        if ($addon->exists && $addon->holders()->exists() && ($kind !== $addon->kind || ($data['feature_key'] ?? $data['metered_key'] ?? null) !== $addon->feature_key || ($data['carrier'] ?? null) !== $addon->carrier)) {
            throw new DomainRuleViolation('Companies have this add-on, so what it is for cannot change. Create another one.');
        }

        return DB::transaction(function () use ($request, $addon, $kind, $data, $prices) {
            $isNew = ! $addon->exists;
            $before = $isNew ? [] : $this->snapshot($addon);
            $addon->fill([
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'kind' => $kind, 'sort_order' => $data['sort_order'], 'is_active' => $request->boolean('is_active'), 'is_public' => $request->boolean('is_public'),
                'feature_key' => $data['feature_key'] ?? $data['metered_key'] ?? null, 'carrier' => $data['carrier'] ?? null, 'credits' => $data['credits'] ?? null, 'validity_days' => $data['validity_days'] ?? null, 'monthly_cap' => $data['monthly_cap'] ?? null,
                'feature_value' => isset($data['feature_key']) && FeatureCatalogue::isSwitch($data['feature_key']) ? 1 : ($data['feature_value'] ?? null),
            ])->save();
            $addon->prices()->delete();
            $addon->prices()->createMany($prices);
            $after = $this->snapshot($addon->refresh());
            $before === $after || $this->audit->record($isNew ? 'addon.created' : 'addon.changed', ($isNew ? 'Created' : 'Updated')." the add-on {$addon->name}", $addon, $before, $after);

            return $addon;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(Addon $addon): array
    {
        return [...$addon->only(['name', 'kind', 'feature_key', 'feature_value', 'carrier', 'credits', 'validity_days', 'monthly_cap', 'is_active', 'is_public']), 'prices' => $addon->prices->map(fn (AddonPrice $p) => $p->money().' '.$p->price_type)->all()];
    }
}
