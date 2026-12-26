<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Plan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PlanController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        return view('platform.plans.index', [
            'plans' => Plan::query()->with(['prices', 'features'])->orderBy('sort_order')->orderBy('id')
                ->withCount(['subscriptions as live_count' => fn ($q) => $q->whereIn('status', [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::Grace])])
                ->get(),
        ]);
    }

    public function create(PlatformSettings $settings): View
    {
        return $this->form(new Plan(['trial_days' => 14, 'grace_days' => $settings->get('default_grace_days'), 'is_public' => true, 'is_active' => true, 'sort_order' => Plan::query()->max('sort_order') + 1]));
    }

    public function store(Request $request): RedirectResponse
    {
        $plan = $this->save($request, new Plan);

        return redirect()->route('platform.plans.index')->with('status', "Plan {$plan->name} created.");
    }

    public function edit(Plan $plan): View
    {
        return $this->form($plan->load(['prices', 'features']));
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $this->save($request, $plan);

        return redirect()->route('platform.plans.index')->with('status', "Plan {$plan->name} saved.");
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        DB::transaction(function () use ($plan) {
            Plan::query()->whereKey($plan->id)->lockForUpdate()->first();

            if ($plan->subscriptions()->exists() || DB::table('subscription_events')->where('plan_id', $plan->id)->exists()) {
                throw new DomainRuleViolation('Companies have used this plan. Turn it off instead, so their history stays readable.');
            }

            $plan->delete();
            $this->audit->record('plan.deleted', "Deleted the plan {$plan->name}", $plan);
        });

        return redirect()->route('platform.plans.index')->with('status', "Plan {$plan->name} deleted.");
    }

    private function form(Plan $plan): View
    {
        return view('platform.plans.form', ['plan' => $plan, 'catalogue' => FeatureCatalogue::all(), 'addons' => Addon::query()->whereNotIn('kind', ['credits', 'service'])->where('is_active', true)->orderBy('name')->get(), 'bundled' => $plan->exists ? DB::table('plan_addons')->where('plan_id', $plan->id)->pluck('quantity', 'addon_id') : collect()]);
    }

    private function save(Request $request, Plan $plan): Plan
    {
        $rules = [
            'name' => ['required', 'string', 'max:80', Rule::unique('plans')->ignore($plan->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'trial_days' => ['required', 'integer', 'between:0,365'],
            'grace_days' => ['required', 'integer', 'between:0,90'],
            'sort_order' => ['required', 'integer', 'between:0,1000'],
            'is_public' => ['boolean'],
            'is_active' => ['boolean'],
            'bundled' => ['nullable', 'array'],
            'bundled.*' => ['nullable', 'integer', 'between:0,10000'],
            'prices' => ['required', 'array', 'min:1', 'max:60'],
            'prices.*.currency' => ['required', Rule::in(config('platform.currencies'))],
            'prices.*.billing_interval' => ['required', Rule::enum(BillingInterval::class)],
            'prices.*.amount' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
        ];

        foreach (FeatureCatalogue::all() as $key => $feature) {
            $rules["features.{$key}"] = $feature['type'] === 'switch'
                ? ['boolean']
                : ['nullable', "required_without:unlimited.{$key}", 'integer', 'min:0', 'max:1000000000'];
            $rules["unlimited.{$key}"] = ['boolean'];
        }

        $names = collect(FeatureCatalogue::all())->mapWithKeys(fn ($f, $key) => ["features.{$key}" => strtolower($f['label'])])->all();
        $data = $request->validate($rules, [
            'prices.required' => 'Add at least one price.',
            'prices.*.amount.regex' => 'Enter an amount such as 49 or 49.50.',
            'features.*.required_without' => 'Enter a number or choose unlimited.',
        ], ['prices.*.amount' => 'amount', 'prices.*.currency' => 'currency', ...$names]);

        $pairs = array_map(fn (array $price) => $price['currency'].$price['billing_interval'], $data['prices']);

        if (count($pairs) !== count(array_unique($pairs))) {
            throw ValidationException::withMessages(['prices' => 'Each currency can have one monthly and one annual price.']);
        }

        return DB::transaction(function () use ($data, $plan, $request) {
            $isNew = ! $plan->exists;
            $before = $isNew ? [] : $this->snapshot($plan);
            $plan->fill([
                'name' => $data['name'],
                'slug' => $isNew ? Str::slug($data['name']).'-'.strtolower(Str::random(4)) : $plan->slug,
                'description' => $data['description'] ?? null,
                'trial_days' => $data['trial_days'],
                'grace_days' => $data['grace_days'],
                'sort_order' => $data['sort_order'],
                'is_public' => $request->boolean('is_public'),
                'is_active' => $request->boolean('is_active'),
            ])->save();

            $plan->prices()->delete();
            $plan->prices()->createMany(array_values($data['prices']));

            foreach (FeatureCatalogue::all() as $key => $feature) {
                $value = match (true) {
                    $feature['type'] === 'switch' => (int) $request->boolean("features.{$key}"),
                    $request->boolean("unlimited.{$key}") => null,
                    default => (int) $data['features'][$key],
                };
                $plan->features()->updateOrCreate(['feature_key' => $key], ['value' => $value]);
            }

            DB::table('plan_addons')->where('plan_id', $plan->id)->delete();

            foreach (Addon::query()->whereIn('id', array_keys(array_filter($data['bundled'] ?? [])))->whereNotIn('kind', ['credits', 'service'])->get() as $addon) {
                DB::table('plan_addons')->insert(['plan_id' => $plan->id, 'addon_id' => $addon->id, 'quantity' => $addon->isSingle() ? 1 : (int) $data['bundled'][$addon->id]]);
            }

            $after = $this->snapshot($plan->refresh());

            if ($before !== $after) {
                $this->audit->record($isNew ? 'plan.created' : 'plan.updated', ($isNew ? 'Created' : 'Updated')." the plan {$plan->name}", $plan, $before, $after);
            }

            return $plan;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(Plan $plan): array
    {
        $plan->load(['prices', 'features']);

        return [
            ...$plan->only(['name', 'description', 'trial_days', 'grace_days', 'is_public', 'is_active']),
            'prices' => $plan->prices->map(fn ($p) => $p->money()->format().' '.$p->billing_interval->value)->sort()->values()->all(),
            'add_ons' => DB::table('plan_addons')->join('addons', 'addons.id', '=', 'plan_addons.addon_id')->where('plan_id', $plan->id)->orderBy('addons.id')->pluck('quantity', 'name')->all(),
            'limits' => $plan->features->sortBy('feature_key')->pluck('value', 'feature_key')->all(),
        ];
    }
}
