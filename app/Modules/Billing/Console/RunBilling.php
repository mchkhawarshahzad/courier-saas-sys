<?php

namespace App\Modules\Billing\Console;

use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Cards;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\ShipmentCredit;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\SubscriptionManager;
use App\Modules\Billing\Tell;
use App\Modules\Billing\TenantAddons;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Everything about money that happens by itself. Each step looks at what is there, so running it twice does nothing new. */
class RunBilling extends Command
{
    private const REMIND_AFTER = [1, 7, 14];

    protected $signature = 'billing:run';

    protected $description = 'Invoice what is due, charge saved cards, end what is not paid';

    public function __construct(
        private readonly CompanyBilling $billing,
        private readonly Invoicing $invoicing,
        private readonly Cards $cards,
        private readonly TenantAddons $addons,
        private readonly ShipmentCredits $credits,
        private readonly SubscriptionManager $subscriptions,
        private readonly PlatformSettings $settings,
    ) {
        parent::__construct();
    }

    public function handle(TenantContext $context): int
    {
        return $context->runAsPlatform(function () {
            $failed = 0;

            Tenant::query()->whereIn('status', [TenantStatus::Active, TenantStatus::Suspended])->whereHas('subscription')->chunkById(200, function ($tenants) use (&$failed) {
                foreach ($tenants as $tenant) {
                    foreach (['drop', 'closeMonths', 'renew', 'charge', 'end', 'remind'] as $step) {
                        // One company's failure must not stop the others, nor the other steps.
                        try {
                            $this->{$step}($tenant);
                        } catch (Throwable $e) {
                            $failed++;
                            report($e);
                        }
                    }
                }
            });

            $failed === 0 || $this->error("{$failed} steps failed. The log says why.");

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        });
    }

    /** Orders and changes that nobody paid. They were wishes, not debts. */
    private function drop(Tenant $tenant): void
    {
        $this->open($tenant)->whereHas('lines', fn ($q) => $q->whereIn('effect', ['change_plan', 'start_addon']))
            ->whereIn('kind', ['change', 'order'])->where('due_at', '<', now())
            ->get()->each(fn (PlatformInvoice $i) => $this->invoicing->void($i, 'Not paid in time'));
    }

    /** What was used in months that are over, at the price agreed for it. */
    private function closeMonths(Tenant $tenant): void
    {
        $month = now($tenant->timezone)->format('Y-m');
        $open = fn () => UsageRecord::query()->where('tenant_id', $tenant->id)->whereNull('invoice_line_id')->whereNotNull('unit_price')->where('month', '<', $month);

        if (! $open()->exists()) {
            return;
        }

        DB::transaction(function () use ($tenant, $open) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $groups = $open()->with('addon')->toBase()->select(['currency', 'addon_id', 'tenant_addon_id', 'unit_price', 'month'])->selectRaw('SUM(quantity) as used')
                ->groupBy('currency', 'addon_id', 'tenant_addon_id', 'unit_price', 'month')->orderBy('month')->orderBy('addon_id')->get()->filter(fn ($g) => $g->used > 0);

            foreach ($groups->groupBy('currency') as $currency => $rows) {
                $lines = [];

                foreach ($rows->values() as $g) {
                    $addon = Addon::query()->findOrFail($g->addon_id);
                    $lines[] = ['kind' => 'usage', 'income' => 'usage', 'addon_id' => $addon->id, 'tenant_addon_id' => $g->tenant_addon_id, 'quantity' => (int) $g->used, 'unit_price' => $g->unit_price,
                        'description' => "{$addon->name}: ".number_format((int) $g->used).' × '.$addon->unit().", {$g->month}", 'amount' => Money::of($g->unit_price, (string) $currency)->times((int) $g->used)->rounded()];
                }

                if ($lines === []) {
                    continue;
                }

                $invoice = $this->invoicing->issue($tenant, 'usage', (string) $currency, $lines, now()->addDays((int) $this->settings->get('payment_terms_days')));

                foreach ($invoice->lines as $i => $line) {
                    $g = $rows->values()[$i];
                    $open()->where('currency', $currency)->where('addon_id', $g->addon_id)->where('unit_price', $g->unit_price)->where('month', $g->month)
                        ->where(fn ($q) => $g->tenant_addon_id === null ? $q->whereNull('tenant_addon_id') : $q->where('tenant_addon_id', $g->tenant_addon_id))->update(['invoice_line_id' => $line->id]);
                }
            }
        });
    }

    private function renew(Tenant $tenant): void
    {
        $this->billing->due($tenant);
    }

    private function charge(Tenant $tenant): void
    {
        $profile = BillingProfile::of($tenant->id);

        if (! $profile->auto_pay || $profile->card_ref === null) {
            return;
        }

        // Nothing is taken from a card for an order that the company did not go through with.
        $this->open($tenant)->where('next_attempt_at', '<=', now()->addHour())->whereDoesntHave('lines', fn ($q) => $q->whereIn('effect', ['change_plan', 'start_addon']))
            ->orderBy('due_at')->get()->each(fn (PlatformInvoice $i) => $this->cards->charge($i));
    }

    private function end(Tenant $tenant): void
    {
        $subscription = Subscription::query()->with('plan')->where('tenant_id', $tenant->id)->firstOrFail();
        $grace = $subscription->plan->grace_days;

        // The first period was used, but never paid.
        $first = $this->open($tenant)->where('due_at', '<=', now()->subDays($grace))->whereHas('lines', fn ($q) => $q->where('effect', 'start_subscription'))->first();

        if ($first && $subscription->status->givesAccess()) {
            $this->subscriptions->endUnpaid($subscription, $first->number);
            Tell::owners($tenant, 'overdue', $first);
        }

        foreach (TenantAddon::query()->with('addon')->where('tenant_id', $tenant->id)->where('status', 'active')->where('period_end', '<=', now())->get() as $held) {
            $renews = $held->auto_renew && $held->isRecurring() && $subscription->status->givesAccess() && ! $subscription->cancel_at_period_end;

            if ($renews && $held->period_end->copy()->addDays($grace)->isFuture()) {
                continue;
            }

            $this->addons->end($held, $renews ? 'Not paid' : 'The time is over');
            // An invoice for nothing but this add-on asks for something that is gone.
            $this->open($tenant)->where('kind', 'renewal')->whereHas('lines', fn ($q) => $q->where('tenant_addon_id', $held->id))->whereDoesntHave('lines', fn ($q) => $q->where(fn ($q) => $q->whereNull('tenant_addon_id')->orWhere('tenant_addon_id', '!=', $held->id)))
                ->get()->each(fn (PlatformInvoice $i) => $this->invoicing->void($i, 'The add-on has ended'));
        }

        if (ShipmentCredit::query()->where('tenant_id', $tenant->id)->where('remaining', '>', 0)->where('expires_at', '<=', now())->exists()) {
            $this->credits->expire($tenant);
        }
    }

    private function remind(Tenant $tenant): void
    {
        foreach ($this->open($tenant)->where('due_at', '<', now()->subDay())->get() as $invoice) {
            $late = (int) $invoice->due_at->diffInDays(now());
            $mark = (string) collect(self::REMIND_AFTER)->filter(fn (int $d) => $d <= $late)->max();

            if (PlatformInvoice::query()->whereKey($invoice->id)->where(fn ($q) => $q->whereNull('last_reminder')->orWhere('last_reminder', '!=', $mark))->update(['last_reminder' => $mark])) {
                Tell::owners($tenant, 'overdue', $invoice);
            }
        }
    }

    /** @return Builder<PlatformInvoice> */
    private function open(Tenant $tenant): Builder
    {
        return PlatformInvoice::query()->where('tenant_id', $tenant->id)->where('status', 'open');
    }
}
