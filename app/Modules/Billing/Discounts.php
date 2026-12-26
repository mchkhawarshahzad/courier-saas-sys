<?php

namespace App\Modules\Billing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\CouponRedemption;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\TenantCoupon;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Which discount an invoice gets. Each line gets at most one; the coupon that saves most goes first. */
class Discounts
{
    /** A company enters a code, or an admin gives it one. */
    public function add(Tenant $tenant, string $code, string $by, ?string $currency): Coupon
    {
        return DB::transaction(function () use ($tenant, $code, $by, $currency) {
            $coupon = Coupon::query()->where('code', mb_strtoupper(trim($code)))->lockForUpdate()->first();

            if (! $coupon || ! $coupon->isOpen()) {
                throw new DomainRuleViolation('This code is not valid.');
            }

            if (TenantCoupon::query()->where('tenant_id', $tenant->id)->where('coupon_id', $coupon->id)->exists()) {
                throw new DomainRuleViolation('You have used this code already.');
            }

            if ($coupon->max_companies !== null && $coupon->companies >= $coupon->max_companies) {
                throw new DomainRuleViolation('This code has been used as often as it may be.');
            }

            if ($coupon->currency !== null && $currency !== null && $coupon->currency !== $currency) {
                throw new DomainRuleViolation("This code is for prices in {$coupon->currency}, and you pay in {$currency}.");
            }

            if ($coupon->new_only && $this->hasPaid($tenant)) {
                throw new DomainRuleViolation('This code is for new companies only.');
            }

            TenantCoupon::create(['tenant_id' => $tenant->id, 'coupon_id' => $coupon->id, 'invoices_left' => $coupon->invoices, 'added_by' => $by]);
            $coupon->increment('companies');

            return $coupon;
        });
    }

    /**
     * @param  list<array{kind: string, plan_id?: int|null, addon_id?: int|null, amount: Money}>  $lines
     * @return array{0: array<int, Money>, 1: array<int, Money>} discount by line, and by coupon
     */
    public function for(Tenant $tenant, string $currency, array $lines): array
    {
        $byLine = $byCoupon = [];
        $open = array_filter($lines, fn (array $l) => $l['amount']->isPositive());
        $coupons = $open === [] ? collect() : $this->usable($tenant, $currency);

        while ($coupons->isNotEmpty() && $open !== []) {
            $best = null;

            foreach ($coupons as $coupon) {
                $shares = $this->shares($coupon, $open, $currency);
                $sum = array_reduce($shares, fn (Money $s, Money $m) => $s->plus($m), Money::zero($currency));

                if ($sum->isPositive() && ($best === null || $sum->isMoreThan($best[2]))) {
                    $best = [$coupon, $shares, $sum];
                }
            }

            if ($best === null) {
                break;
            }

            $byLine += $best[1];
            $byCoupon[$best[0]->id] = $best[2];
            $open = array_diff_key($open, $best[1]);
            $coupons = $coupons->reject(fn (Coupon $c) => $c->id === $best[0]->id);
        }

        return [$byLine, $byCoupon];
    }

    /** @param  array<int, Money>  $byCoupon */
    public function redeem(PlatformInvoice $invoice, array $byCoupon): void
    {
        foreach ($byCoupon as $couponId => $amount) {
            CouponRedemption::create(['tenant_id' => $invoice->tenant_id, 'coupon_id' => $couponId, 'invoice_id' => $invoice->id, 'amount' => $amount->amount()]);
            $held = TenantCoupon::query()->where('tenant_id', $invoice->tenant_id)->where('coupon_id', $couponId)->whereNotNull('invoices_left')->first();

            if ($held) {
                $left = max(0, (int) $held->invoices_left - 1);
                $held->update(['invoices_left' => $left, 'ended_at' => $left === 0 ? now() : null]);
            }
        }
    }

    /** The invoice is void, so its coupons can be used again. */
    public function giveBack(PlatformInvoice $invoice): void
    {
        foreach (CouponRedemption::query()->where('tenant_id', $invoice->tenant_id)->where('invoice_id', $invoice->id)->get() as $used) {
            $held = TenantCoupon::query()->where('tenant_id', $invoice->tenant_id)->where('coupon_id', $used->coupon_id)->whereNotNull('invoices_left')->first();
            $held?->update(['invoices_left' => $held->invoices_left + 1, 'ended_at' => null]);
            $used->delete();
        }
    }

    /** @return Collection<int, Coupon> */
    private function usable(Tenant $tenant, string $currency): Collection
    {
        $held = TenantCoupon::query()->with('coupon.items')->where('tenant_id', $tenant->id)->whereNull('ended_at')->get()->pluck('coupon');
        $forAll = Coupon::query()->with('items')->whereNull('code')->where('is_active', true)->get()->filter(fn (Coupon $c) => $c->isOpen());
        $isNew = $forAll->contains('new_only', true) && ! $this->hasPaid($tenant);
        $forAll = $forAll->filter(fn (Coupon $c) => (! $c->new_only || $isNew)
            && ($c->invoices === null || $c->redemptions()->where('tenant_id', $tenant->id)->count() < $c->invoices));

        /** @var Collection<int, Coupon> $all */
        $all = $held->concat($forAll)->filter(fn (Coupon $c) => $c->currency === null || $c->currency === $currency)->values();

        return $all;
    }

    /**
     * @param  array<int, array{kind: string, plan_id?: int|null, addon_id?: int|null, amount: Money}>  $lines
     * @return array<int, Money>
     */
    private function shares(Coupon $coupon, array $lines, string $currency): array
    {
        $lines = array_filter($lines, fn (array $l) => $coupon->covers($l['kind'], $l['plan_id'] ?? null, $l['addon_id'] ?? null));

        if ($lines === []) {
            return [];
        }

        if ($coupon->percent !== null) {
            return array_map(fn (array $l) => Money::least($l['amount'], $l['amount']->share($coupon->percent, 100)), $lines);
        }

        $sum = array_reduce($lines, fn (Money $s, array $l) => $s->plus($l['amount']), Money::zero($currency));
        $rest = Money::least($sum, Money::of((string) $coupon->amount, $currency)->rounded());
        $whole = $rest;
        $shares = [];

        foreach ($lines as $i => $l) {
            // The last line takes what rounding left over, so the discount is exactly the amount of the coupon.
            $shares[$i] = $i === array_key_last($lines) ? $rest : Money::least($rest, $whole->share($l['amount']->amount(), $sum->amount()));
            $rest = $rest->minus($shares[$i]);
        }

        return $shares;
    }

    private function hasPaid(Tenant $tenant): bool
    {
        return PlatformPayment::query()->where('tenant_id', $tenant->id)->where('method', '!=', 'credit')->exists();
    }
}
