<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLog;
use App\Core\Audit\AuditLogger;
use App\Core\Money\Money;
use App\Core\Support\Regions;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Billing\Models\TenantCoupon;
use App\Modules\Billing\Models\TenantFeatureOverride;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\TenantAddons;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Onboarding\Rules\AvailableSlug;
use App\Modules\Onboarding\Signup;
use App\Modules\Onboarding\TenantProvisioner;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Modules\Platform\TenantLifecycle;
use App\Modules\Privacy\Jobs\PurgeCompany;
use App\Modules\Privacy\Purge;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantController
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(TenantStatus::class)],
            'subscription' => ['nullable', Rule::enum(SubscriptionStatus::class)],
            'plan' => ['nullable', 'string', 'max:26'],
        ]);

        $tenants = Tenant::query()->with(['subscription.plan', 'requestedPlan'])
            ->withCount(['users as staff_count' => fn ($q) => $q->where('type', 'staff')->where('is_active', true)])
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereAny(['name', 'slug', 'email'], 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['subscription'] ?? null, fn ($q, $status) => $q->whereHas('subscription', fn ($q) => $q->where('status', $status)))
            ->when($filters['plan'] ?? null, fn ($q, $plan) => $q->whereHas('subscription.plan', fn ($q) => $q->where('ulid', $plan)))
            ->latest('id')->paginate(25)->withQueryString();

        return view('platform.tenants.index', ['tenants' => $tenants, 'filters' => $filters, 'plans' => Plan::query()->orderBy('sort_order')->get()]);
    }

    public function create(): View
    {
        return view('platform.tenants.create', ['countries' => Regions::countries(), 'plans' => $this->sellablePlans()]);
    }

    /** Creates and approves in one step, for customers signed by the sales team. */
    public function store(Request $request, TenantProvisioner $provisioner, TenantLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:120'],
            'slug' => ['required', new AvailableSlug],
            'country' => ['required', Rule::in(array_keys(Regions::countries()))],
            'owner_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'phone' => ['nullable', 'string', 'max:40'],
            ...self::termsRules(),
        ]);
        $data['email'] = mb_strtolower($data['email']);

        $tenant = DB::transaction(function () use ($data, $provisioner, $lifecycle, $request) {
            $tenant = $provisioner->create($data);
            [$plan, $interval, $price] = self::terms($data);

            return $lifecycle->approve($tenant, $plan, $interval, $price, $request->boolean('trial'));
        });

        return redirect()->route('platform.tenants.show', $tenant)->with('status', "{$tenant->name} is active. {$tenant->email} has been sent a sign-in link.");
    }

    public function show(Tenant $tenant, Entitlements $entitlements): View
    {
        $tenant->load(['subscription.plan', 'requestedPlan.prices', 'domains', 'primaryDomain']);
        $requested = BillingInterval::tryFrom((string) $tenant->requested_interval) ?? BillingInterval::Monthly;
        $overrides = TenantFeatureOverride::query()->where('tenant_id', $tenant->id)->get()->keyBy('feature_key');

        $addons = $tenant->subscription ? TenantAddons::active($tenant) : collect();

        return view('platform.tenants.show', [
            'purgeFrom' => app(Purge::class)->possibleFrom($tenant),
            'tenant' => $tenant,
            'subscription' => $tenant->subscription,
            'events' => $tenant->subscription?->events()->with('plan')->limit(12)->get() ?? collect(),
            'plans' => $this->sellablePlans(),
            'suggested' => $tenant->requestedPlan ? Signup::suggestedPrice($tenant, $tenant->requestedPlan, $requested) : null,
            'owners' => User::query()->where('tenant_id', $tenant->id)->staff()->whereHas('roles', fn ($q) => $q->where('key', Role::OWNER))->get(),
            'features' => collect(FeatureCatalogue::all())->map(fn ($f, $key) => [
                ...$f,
                'value' => $entitlements->value($tenant, $key),
                'used' => $entitlements->usage($tenant, $key),
                'override' => $overrides->get($key),
                'extra' => $addons->contains(fn (array $a) => $a['addon']->kind === 'feature' && $a['addon']->feature_key === $key),
            ]),
            'addons' => $addons,
            'waiting' => TenantAddon::query()->with('addon')->where('tenant_id', $tenant->id)->where('status', 'pending')->get(),
            'sellable' => Addon::query()->with('prices')->where('is_active', true)->orderBy('name')->get(),
            'invoices' => PlatformInvoice::query()->where('tenant_id', $tenant->id)->latest('id')->limit(6)->get(),
            'shipmentCredits' => app(ShipmentCredits::class)->balance($tenant),
            'balance' => $tenant->subscription ? Invoicing::balance($tenant, $tenant->subscription->currency) : null,
            'coupons' => TenantCoupon::query()->with('coupon')->where('tenant_id', $tenant->id)->whereNull('ended_at')->get(),
            'profile' => BillingProfile::of($tenant->id),
            'grants' => SupportAccessGrant::query()->with('admin')->where('tenant_id', $tenant->id)->latest('id')->limit(5)->get(),
            'activity' => AuditLog::query()->where('tenant_id', $tenant->id)->latest('id')->limit(10)->get(),
        ]);
    }

    public function status(Request $request, Tenant $tenant, TenantLifecycle $lifecycle): RedirectResponse
    {
        $action = $request->validate(['action' => ['required', 'in:approve,reject,suspend,reactivate,terminate']])['action'];

        if ($action === 'approve') {
            [$plan, $interval, $price] = self::terms($request->validate(self::termsRules()));
            $lifecycle->approve($tenant, $plan, $interval, $price, $request->boolean('trial'));
        } elseif ($action === 'reactivate') {
            $lifecycle->reactivate($tenant);
        } else {
            $rules = ['reason' => ['required', 'string', 'max:500']];

            if ($action === 'terminate') {
                $rules['confirm'] = ['required', Rule::in([$tenant->slug])];
            }

            $reason = $request->validate($rules, ['confirm.in' => "Type {$tenant->slug} to confirm."])['reason'];
            $lifecycle->{$action}($tenant, $reason);
        }

        $done = ['approve' => 'approved', 'reject' => 'rejected', 'suspend' => 'suspended', 'reactivate' => 'active again', 'terminate' => 'terminated'][$action];

        return back()->with('status', "{$tenant->name} is {$done}.");
    }

    /** Deletes a closed company after its time. Done in the background, because a large one takes a while. */
    public function purge(Request $request, Tenant $tenant, Purge $purge, AuditLogger $audit): RedirectResponse
    {
        $request->validate(['confirm' => ['required', Rule::in([$tenant->slug])]], ['confirm.in' => "Type {$tenant->slug} to confirm."]);
        $purge->assertPossible($tenant);
        $audit->record('tenant.purge_ordered', "Ordered the deletion of all data of {$tenant->name}", $tenant);
        PurgeCompany::dispatch($tenant->id);

        return back()->with('status', "All data of {$tenant->name} is being deleted.");
    }

    public function override(Request $request, Tenant $tenant, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'feature' => ['required', Rule::in(FeatureCatalogue::keys())],
            'mode' => ['required', 'in:plan,unlimited,value'],
            'value' => ['required_if:mode,value', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'reason' => ['required_unless:mode,plan', 'nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ]);
        $label = FeatureCatalogue::all()[$data['feature']]['label'];

        DB::transaction(function () use ($tenant, $data, $label, $audit) {
            $current = TenantFeatureOverride::query()->where('tenant_id', $tenant->id)->where('feature_key', $data['feature'])->first();
            $old = $current ? ['value' => $current->value ?? 'unlimited'] : ['value' => 'plan'];

            if ($data['mode'] === 'plan') {
                $current?->delete();
                $new = ['value' => 'plan'];
            } else {
                $value = $data['mode'] === 'unlimited' ? null : (int) $data['value'];
                $value = FeatureCatalogue::isSwitch($data['feature']) ? min($value ?? 1, 1) : $value;
                TenantFeatureOverride::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'feature_key' => $data['feature']],
                    ['value' => $value, 'reason' => $data['reason'], 'expires_at' => $data['expires_at'] ?? null],
                );
                $new = ['value' => $value ?? 'unlimited', 'reason' => $data['reason'], 'until' => $data['expires_at'] ?? null];
            }

            $audit->record('tenant.limit_changed', "Changed the limit \"{$label}\"", $tenant, $old, $new, $tenant);
        });

        return back()->with('status', "{$label} updated.");
    }

    /** @return array<string, mixed> */
    public static function termsRules(): array
    {
        return [
            'plan' => ['required', Rule::exists('plans', 'ulid')->where('is_active', true)],
            'interval' => ['required', Rule::enum(BillingInterval::class)],
            'currency' => ['required', Rule::in(config('platform.currencies'))],
            'amount' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,4})?$/'],
            'trial' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{Plan, BillingInterval, Money}
     */
    public static function terms(array $data): array
    {
        return [
            Plan::query()->where('ulid', $data['plan'])->firstOrFail(),
            BillingInterval::from($data['interval']),
            Money::of($data['amount'], $data['currency']),
        ];
    }

    /** @return Collection<int, Plan> */
    private function sellablePlans(): Collection
    {
        return Plan::query()->where('is_active', true)->with('prices')->orderBy('sort_order')->get();
    }
}
