<?php

namespace App\Modules\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\CreditEntry;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformInvoiceLine;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\TenantAddon;
use App\Tenancy\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Invoices of the platform, and the money for them. The company is locked first in every method, so two
 * things that happen to one company at the same time wait for each other.
 *
 * @phpstan-type Line array{kind: string, income: string, description: string, amount: Money, plan_id?: int|null, addon_id?: int|null, tenant_addon_id?: int|null, quantity?: int, unit_price?: string, period_start?: CarbonInterface|null, period_end?: CarbonInterface|null, effect?: string|null, effect_data?: array<string, mixed>|null, effect_key?: string|null}
 */
class Invoicing
{
    public function __construct(
        private readonly Discounts $discounts,
        private readonly InvoiceEffects $effects,
        private readonly PlatformSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Writes an invoice. If credit or a discount covers all of it, it is paid at once.
     *
     * @param  non-empty-list<Line>  $lines
     */
    public function issue(Tenant $tenant, string $kind, string $currency, array $lines, CarbonInterface $due, ?string $note = null): PlatformInvoice
    {
        return DB::transaction(function () use ($tenant, $kind, $currency, $lines, $due, $note) {
            $this->lock($tenant);
            [$byLine, $byCoupon] = $this->discounts->for($tenant, $currency, $lines);
            [$taxName, $taxRate] = $this->taxOf($tenant);
            $net = $tax = Money::zero($currency);
            $rows = [];

            foreach ($lines as $i => $line) {
                $discount = $byLine[$i] ?? Money::zero($currency);
                $lineNet = $line['amount']->minus($discount);
                $lineTax = $lineNet->share($taxRate, 100);
                $net = $net->plus($lineNet);
                $tax = $tax->plus($lineTax);
                $rows[] = [
                    ...$line, 'tenant_id' => $tenant->id, 'position' => $i + 1, 'quantity' => $line['quantity'] ?? 1, 'unit_price' => $line['unit_price'] ?? $line['amount']->amount(),
                    'amount' => $line['amount']->amount(), 'discount' => $discount->amount(), 'net' => $lineNet->amount(), 'tax' => $lineTax->amount(),
                ];
            }

            $total = $net->plus($tax);
            $invoice = PlatformInvoice::create([
                'tenant_id' => $tenant->id, 'number' => $this->settings->get('invoice_prefix').str_pad((string) self::next('invoice'), 6, '0', STR_PAD_LEFT),
                'kind' => $kind, 'status' => 'open', 'currency' => $currency, 'net' => $net->amount(), 'tax' => $tax->amount(), 'total' => $total->amount(),
                'tax_name' => $taxName, 'tax_rate' => $taxRate, 'buyer' => $this->buyer($tenant), 'seller' => $this->seller(), 'note' => $note, 'issued_at' => now(), 'due_at' => $due,
                'next_attempt_at' => $due, 'paid' => '0', 'refunded' => '0',
            ]);
            $invoice->lines()->createMany($rows);
            $this->discounts->redeem($invoice, $byCoupon);
            $this->audit->record('billing.invoiced', "Invoice {$invoice->number}: {$total}", $invoice, [], ['total' => $total->amount(), 'due' => $due->toIso8601String()], $tenant);

            if ($total->isNegative()) {
                $this->credit($tenant, $total->negated(), "From invoice {$invoice->number}", $invoice);
                $this->settle($invoice);
            } else {
                $this->useCredit($tenant, $invoice);
                $invoice->due()->isPositive() ? Tell::owners($tenant, 'invoice', $invoice) : $this->settle($invoice);
            }

            return $invoice->refresh();
        });
    }

    /**
     * Money has arrived. The key says which money: coming with the same key again changes nothing. What is more than
     * the invoice asks for becomes credit.
     */
    public function receive(PlatformInvoice $invoice, string $method, string $key, Money $amount, string $reference, ?CarbonInterface $at = null, ?string $details = null): PlatformPayment
    {
        return DB::transaction(function () use ($invoice, $method, $key, $amount, $reference, $at, $details) {
            $tenant = $this->lock($invoice->tenant);

            if ($known = PlatformPayment::query()->where('operation_key', $key)->first()) {
                return $known;
            }

            /** @var PlatformInvoice $invoice */
            $invoice = PlatformInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($amount->currency !== $invoice->currency || ! $amount->isPositive()) {
                throw new DomainRuleViolation("The payment must be an amount in {$invoice->currency}.");
            }

            $applied = $invoice->isOpen() ? Money::least($amount, $invoice->due()) : Money::zero($invoice->currency);
            $payment = PlatformPayment::create([
                'tenant_id' => $tenant->id, 'invoice_id' => $invoice->id, 'method' => $method, 'reference' => $reference, 'operation_key' => $key, 'currency' => $invoice->currency,
                'amount' => $amount->amount(), 'applied' => $applied->amount(), 'details' => $details, 'recorded_by' => self::actor(), 'received_at' => $at ?? now(),
            ]);
            $rest = $amount->minus($applied);

            if ($rest->isPositive()) {
                $this->credit($tenant, $rest, "Paid more than invoice {$invoice->number} asked for", $invoice);
            }

            if ($invoice->isOpen()) {
                $invoice->update(['paid' => $invoice->money('paid')->plus($applied)->amount()]);
            }

            $this->audit->record('billing.paid', "Payment of {$amount} for {$invoice->number}", $invoice, [], ['method' => $method, 'reference' => $reference], $tenant);

            if ($invoice->isOpen() && ! $invoice->due()->isPositive()) {
                $this->settle($invoice);
                Tell::owners($tenant, 'paid', $invoice);
            }

            return $payment;
        });
    }

    /** Withdraws an open invoice. What was paid on it becomes credit. */
    public function void(PlatformInvoice $invoice, string $reason): PlatformInvoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $tenant = $this->lock($invoice->tenant);
            /** @var PlatformInvoice $invoice */
            $invoice = PlatformInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if (! $invoice->isOpen()) {
                throw new DomainRuleViolation('Only an open invoice can be withdrawn. Refund a paid one.');
            }

            if ($invoice->money('paid')->isPositive()) {
                $this->credit($tenant, $invoice->money('paid'), "Invoice {$invoice->number} was withdrawn", $invoice);
            }

            $invoice->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason, 'next_attempt_at' => null]);
            PlatformInvoiceLine::query()->where('tenant_id', $tenant->id)->where('invoice_id', $invoice->id)->update(['effect_key' => null]);
            TenantAddon::query()->where('tenant_id', $tenant->id)->where('status', 'pending')->whereIn('id', $invoice->lines->pluck('tenant_addon_id')->filter())
                ->update(['status' => 'ended', 'ended_at' => now(), 'end_reason' => $reason]);
            $this->discounts->giveBack($invoice);
            $this->audit->record('billing.voided', "Withdrew invoice {$invoice->number}", $invoice, ['status' => 'open'], ['status' => 'void', 'reason' => $reason], $tenant);

            return $invoice;
        });
    }

    /** Adds to the credit of a company, or takes from it. The company must be locked. */
    public function credit(Tenant $tenant, Money $amount, string $reason, ?PlatformInvoice $invoice = null): CreditEntry
    {
        return DB::transaction(function () use ($tenant, $amount, $reason, $invoice) {
            $this->lock($tenant);
            $after = self::balance($tenant, $amount->currency)->plus($amount);

            if ($after->isNegative()) {
                throw new DomainRuleViolation('The company does not have that much credit.');
            }

            return CreditEntry::create(['tenant_id' => $tenant->id, 'currency' => $amount->currency, 'amount' => $amount->amount(), 'balance_after' => $after->amount(), 'reason' => $reason, 'invoice_id' => $invoice?->id, 'recorded_by' => self::actor()]);
        });
    }

    public static function balance(Tenant $tenant, string $currency): Money
    {
        return Money::of(CreditEntry::query()->where('tenant_id', $tenant->id)->where('currency', $currency)->latest('id')->value('balance_after') ?? '0', $currency);
    }

    /** Numbers without gaps: the row stays locked until the invoice is written or given up. */
    public static function next(string $name): int
    {
        // Not "insert ignore": that takes a shared lock first, and two of those wait for each other for ever.
        DB::table('platform_counters')->upsert(['name' => $name, 'last' => 0], ['name'], ['last' => DB::raw('last')]);
        $last = (int) DB::table('platform_counters')->where('name', $name)->lockForUpdate()->value('last') + 1;
        DB::table('platform_counters')->where('name', $name)->update(['last' => $last]);

        return $last;
    }

    /** @return array{0: string|null, 1: string} name and percentage of the tax this company pays */
    public function taxOf(Tenant $tenant): array
    {
        $profile = BillingProfile::of($tenant->id);
        $rates = collect((array) $this->settings->get('tax_rates'));
        $country = $profile->country ?? $tenant->country;
        $rate = $rates->firstWhere('country', $country) ?? $rates->firstWhere('country', '*');

        return $profile->tax_exempt || ! $rate ? [null, '0'] : [(string) $rate['name'], (string) $rate['rate']];
    }

    public static function actor(): string
    {
        return Auth::guard('platform')->user()->name ?? Auth::guard('web')->user()->name ?? 'System';
    }

    private function useCredit(Tenant $tenant, PlatformInvoice $invoice): void
    {
        $use = Money::least(self::balance($tenant, $invoice->currency), $invoice->due());

        if ($use->isPositive()) {
            $this->credit($tenant, $use->negated(), "Used for invoice {$invoice->number}", $invoice);
            PlatformPayment::create([
                'tenant_id' => $tenant->id, 'invoice_id' => $invoice->id, 'method' => 'credit', 'reference' => 'Credit', 'operation_key' => "credit:{$invoice->id}", 'currency' => $invoice->currency,
                'amount' => $use->amount(), 'applied' => $use->amount(), 'recorded_by' => 'System', 'received_at' => now(),
            ]);
            $invoice->update(['paid' => $use->amount()]);
        }
    }

    private function settle(PlatformInvoice $invoice): void
    {
        $invoice->update(['status' => 'paid', 'paid' => $invoice->total, 'paid_at' => now(), 'next_attempt_at' => null]);

        foreach ($invoice->lines()->get() as $line) {
            $this->effects->apply($invoice, $line);
        }
    }

    private function lock(Tenant $tenant): Tenant
    {
        return Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
    }

    /** @return array<string, string|null> */
    private function buyer(Tenant $tenant): array
    {
        $profile = BillingProfile::of($tenant->id);

        return ['name' => $profile->name ?? $tenant->name, 'address' => $profile->address ?? (implode(', ', array_filter([$tenant->address, $tenant->city])) ?: null), 'country' => $profile->country ?? $tenant->country, 'email' => $profile->email ?? $tenant->email, 'tax_number' => $profile->tax_number];
    }

    /** @return array<string, string|null> */
    private function seller(): array
    {
        return ['name' => $this->settings->get('seller_name'), 'address' => $this->settings->get('seller_address'), 'tax_number' => $this->settings->get('seller_tax_number'), 'bank' => $this->settings->get('bank_details')];
    }
}
