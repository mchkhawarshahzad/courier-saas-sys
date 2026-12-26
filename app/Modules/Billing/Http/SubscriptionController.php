<?php

namespace App\Modules\Billing\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Support\Regions;
use App\Modules\Billing\Cards;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Discounts;
use App\Modules\Billing\Entitlements;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\FeatureCatalogue;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\CreditEntry;
use App\Modules\Billing\Models\CreditUse;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Billing\Models\TenantCoupon;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Billing\TenantAddons;
use App\Modules\Finance\Document;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** The subscription as the company sees it, and what its owner can do with it. */
class SubscriptionController
{
    public function __construct(private readonly TenantContext $context, private readonly CompanyBilling $billing) {}

    public function show(Entitlements $entitlements, ShipmentCredits $credits): View
    {
        $tenant = $this->tenant();
        $s = $tenant->subscription()->with(['plan', 'nextPlan'])->first();

        return view('tenant.subscription.show', [
            'subscription' => $s,
            'features' => collect(FeatureCatalogue::all())->map(fn ($f, $key) => [...$f, 'key' => $key, 'value' => $entitlements->value($tenant, $key), 'used' => $entitlements->usage($tenant, $key)]),
            'addons' => $s ? TenantAddons::active($tenant) : collect(),
            'waiting' => TenantAddon::query()->with('addon')->where('status', 'pending')->get(),
            'open' => PlatformInvoice::query()->where('status', 'open')->orderBy('due_at')->get(),
            'credits' => $credits->balance($tenant), 'balance' => $s ? Invoicing::balance($tenant, $s->currency) : null,
            'coupons' => TenantCoupon::query()->with('coupon')->whereNull('ended_at')->get(),
            'profile' => BillingProfile::of($tenant->id),
            'events' => $s?->events()->with('plan')->paginate(8),
        ]);
    }

    public function plans(): View
    {
        $s = $this->tenant()->subscription()->with('plan')->firstOrFail();

        return view('tenant.subscription.plans', ['subscription' => $s, 'plans' => $this->offered($s->currency, $s->plan_id)]);
    }

    /** Shows what a change costs before anything happens. */
    public function preview(Request $request): View
    {
        [$plan, $interval, $price] = $this->chosen($request);
        $tenant = $this->tenant();

        return view('tenant.subscription.preview', ['plan' => $plan, 'interval' => $interval, 'price' => $price, 'subscription' => $tenant->subscription()->with('plan')->firstOrFail(), 'quote' => $this->billing->quote($tenant, $plan, $interval, $price),
            'tax' => app(Invoicing::class)->taxOf($tenant)]);
    }

    public function change(Request $request): RedirectResponse
    {
        [$plan, $interval, $price] = $this->chosen($request);
        $invoice = $this->billing->change($this->tenant(), $plan, $interval, $price);

        if ($invoice?->isOpen()) {
            return to_route('tenant.subscription.invoice', $invoice)->with('status', "{$plan->name} starts when this invoice is paid.");
        }

        return to_route('tenant.subscription')->with('status', $this->tenant()->subscription()->value('next_plan_id') === $plan->id ? "{$plan->name} starts with the next period." : "You are on {$plan->name} now.");
    }

    public function keepPlan(SubscriptionManager $manager): RedirectResponse
    {
        $manager->keepPlan($this->tenant()->subscription()->firstOrFail());
        $this->billing->due($this->tenant());

        return back()->with('status', 'Your plan stays as it is.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $this->billing->cancel($this->tenant(), false, $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null);

        return back()->with('status', 'Your subscription will not renew.');
    }

    public function keep(SubscriptionManager $manager): RedirectResponse
    {
        $manager->keep($this->tenant()->subscription()->firstOrFail());
        $this->billing->due($this->tenant());

        return back()->with('status', 'Your subscription goes on.');
    }

    public function addons(): View
    {
        $tenant = $this->tenant();
        $s = $tenant->subscription()->firstOrFail();

        return view('tenant.subscription.addons', [
            'subscription' => $s, 'held' => TenantAddon::query()->with('addon')->whereIn('status', ['active', 'pending'])->latest('id')->get(), 'active' => TenantAddons::active($tenant),
            'offers' => Addon::query()->with('prices')->where('is_active', true)->where('is_public', true)->whereHas('prices', fn ($q) => $q->where('currency', $s->currency))->orderBy('sort_order')->orderBy('name')->get(),
            'uses' => CreditUse::query()->with('shipment:id,tracking_no')->latest('id')->simplePaginate(15),
        ]);
    }

    public function buy(Request $request, Addon $addon): RedirectResponse
    {
        abort_unless($addon->is_active && $addon->is_public, 404);
        $data = $request->validate(['price_type' => ['required', 'in:one_time,monthly,annual,usage'], 'quantity' => ['nullable', 'integer', 'between:1,1000']]);
        $held = $this->billing->buy($this->tenant(), $addon->load('prices'), $data['price_type'] === 'usage' ? null : $data['price_type'], (int) ($data['quantity'] ?? 1));

        if ($held->status === 'active') {
            return back()->with('status', "{$addon->name} is active.");
        }

        return to_route('tenant.subscription.invoice', PlatformInvoice::query()->whereHas('lines', fn ($q) => $q->where('tenant_addon_id', $held->id))->latest('id')->firstOrFail())->with('status', "{$addon->name} starts when this invoice is paid.");
    }

    public function renewal(Request $request, TenantAddon $held, TenantAddons $addons): RedirectResponse
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        // Without a price per period there is nothing to renew: paying per use just stops.
        if (! $on && $held->status === 'active' && $held->amount === null && $held->source === 'purchased') {
            $addons->end($held, 'Stopped by the company');

            return back()->with('status', 'Stopped. What was used is on the next invoice.');
        }

        $addons->renewal($held, (bool) $on);

        return back()->with('status', $on ? 'It renews again.' : 'It ends with the period that is paid.');
    }

    public function coupon(Request $request, Discounts $discounts): RedirectResponse
    {
        $tenant = $this->tenant();
        $coupon = $discounts->add($tenant, $request->validate(['code' => ['required', 'string', 'max:40']])['code'], Invoicing::actor(), $tenant->subscription()->value('currency'));

        return back()->with('status', "{$coupon->name}: {$coupon->describe()}, from your next invoice on.");
    }

    public function profile(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['name' => ['nullable', 'string', 'max:160'], 'email' => ['nullable', 'email:rfc', 'max:191'], 'address' => ['nullable', 'string', 'max:500'], 'country' => ['nullable', Rule::in(array_keys(Regions::countries()))], 'tax_number' => ['nullable', 'string', 'max:60']]);
        $profile = BillingProfile::of($this->tenant()->id);
        $old = $profile->only(array_keys($data));
        $profile->fill([...$data, 'auto_pay' => $request->boolean('auto_pay')])->save();
        $audit->record('billing.profile_updated', 'Changed the billing details', $profile, $old, $data);

        return back()->with('status', 'Saved. New invoices use these details.');
    }

    public function invoices(): View
    {
        return view('tenant.subscription.invoices', ['invoices' => PlatformInvoice::query()->latest('id')->paginate(20), 'entries' => CreditEntry::query()->latest('id')->limit(20)->get()]);
    }

    public function invoice(Request $request, PlatformInvoice $invoice, Cards $cards): View|RedirectResponse
    {
        if ($request->filled('paid')) {
            $cards->returned($invoice, (string) $request->query('paid'));

            return to_route('tenant.subscription.invoice', $invoice)->with('status', $invoice->refresh()->isOpen() ? 'Your bank is still working on it. We email you when the payment is here.' : 'Thank you. Your payment is here.');
        }

        return view('tenant.subscription.invoice', ['i' => $invoice->load(['lines', 'payments', 'refunds', 'attemptLog']), 'byCard' => $invoice->isOpen() && Stripe::isOpen($invoice->currency), 'profile' => BillingProfile::of($invoice->tenant_id)]);
    }

    public function pdf(PlatformInvoice $invoice): Response
    {
        return Document::render('billing.pdf', $invoice->number, ['i' => $invoice->load('lines')]);
    }

    public function pay(Request $request, PlatformInvoice $invoice, Cards $cards): RedirectResponse
    {
        if ($request->input('with') === 'saved') {
            $cards->charge($invoice);
            $invoice->refresh();

            if ($invoice->isOpen()) {
                throw new DomainRuleViolation($invoice->attemptLog()->latest('number')->value('message') ?? 'The payment did not go through.');
            }

            return back()->with('status', 'Thank you. Your payment is here.');
        }

        return redirect()->away($cards->page($invoice, $request->boolean('keep_card'), route('tenant.subscription.invoice', $invoice)));
    }

    public function forgetCard(Cards $cards): RedirectResponse
    {
        $cards->forget(BillingProfile::of($this->tenant()->id));

        return back()->with('status', 'The card is removed.');
    }

    private function tenant(): Tenant
    {
        return $this->context->tenantOrFail();
    }

    /** @return Collection<int, Plan> plans on sale in this currency */
    private function offered(string $currency, int $current): Collection
    {
        return Plan::query()->with(['prices' => fn ($q) => $q->where('currency', $currency), 'features'])->where('is_active', true)->where(fn ($q) => $q->where('is_public', true)->orWhere('id', $current))
            ->whereHas('prices', fn ($q) => $q->where('currency', $currency))
            // Nobody moves a company to a plan for nothing but the platform.
            ->where(fn ($q) => $q->where('id', $current)->orWhereDoesntHave('prices', fn ($q) => $q->where('currency', $currency)->where('amount', 0)))->orderBy('sort_order')->get();
    }

    /** @return array{0: Plan, 1: BillingInterval, 2: Money} at the price of the plan: nothing about money comes from the browser */
    private function chosen(Request $request): array
    {
        $data = $request->validate(['plan' => ['required', 'string', 'max:26'], 'interval' => ['required', Rule::enum(BillingInterval::class)]]);
        $s = $this->tenant()->subscription()->firstOrFail();
        $plan = $this->offered($s->currency, $s->plan_id)->firstWhere('ulid', $data['plan']);
        $interval = BillingInterval::from($data['interval']);
        $price = $plan?->priceFor($s->currency, $interval);

        if (! $plan || ! $price) {
            throw new DomainRuleViolation('This plan is not on sale for you. Choose another one.');
        }

        $this->fits($plan, $s->plan_id);

        return [$plan, $interval, $price];
    }

    /** A smaller plan must hold what is there already, or nobody could add anything and not know why. */
    private function fits(Plan $plan, int $current): void
    {
        $over = collect($plan->id === $current ? [] : ['staff_users', 'branches', 'riders', 'merchants', 'storage_mb', 'custom_domains'])->filter(function (string $key) use ($plan) {
            $limit = $plan->featureValue($key);

            if ($limit === null) {
                return false;
            }

            foreach (TenantAddons::active($this->tenant(), 'feature')->filter(fn (array $a) => $a['held'] !== null && $a['addon']->feature_key === $key) as $a) {
                if ($a['addon']->feature_value === null) {
                    return false;
                }

                $limit += $a['addon']->feature_value * $a['quantity'];
            }

            return app(Entitlements::class)->usage($this->tenant(), $key) > $limit;
        });

        if ($over->isNotEmpty()) {
            throw new DomainRuleViolation("You use more than {$plan->name} includes: ".$over->map(fn (string $key) => strtolower(FeatureCatalogue::all()[$key]['label']))->join(', ', ' and ').'. Reduce it first.');
        }
    }
}
