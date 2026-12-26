<?php

namespace App\Modules\Billing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\TenantAddon;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The add-ons a company has: bought, given, or part of its plan. */
class TenantAddons
{
    public function __construct(private readonly ShipmentCredits $credits, private readonly AuditLogger $audit) {}

    /**
     * Everything that works now. An add-on of the plan has no row of its own, so it follows the plan at once.
     *
     * @return Collection<int, array{addon: Addon, quantity: int, usage_price: string|null, currency: string|null, held: TenantAddon|null}>
     */
    public static function active(Tenant $tenant, ?string $kind = null): Collection
    {
        $only = fn ($q) => $q->when($kind, fn ($q) => $q->where('kind', $kind));
        $held = TenantAddon::query()->with('addon')->where('tenant_id', $tenant->id)->where('status', 'active')->whereHas('addon', $only)->orderBy('id')->get()
            ->map(fn (TenantAddon $t) => ['addon' => $t->addon, 'quantity' => $t->quantity, 'usage_price' => $t->usage_price, 'currency' => $t->currency, 'held' => $t]);
        $subscription = $tenant->subscription()->first();
        $bundled = $subscription === null ? collect() : Addon::query()->with('prices')->tap($only)
            ->join('plan_addons', 'plan_addons.addon_id', '=', 'addons.id')->where('plan_addons.plan_id', $subscription->plan_id)
            ->orderBy('addons.id')->get(['addons.*', 'plan_addons.quantity as bundled'])
            ->map(fn (Addon $a) => ['addon' => $a, 'quantity' => (int) $a->getAttribute('bundled'), 'usage_price' => $a->price('usage', $subscription->currency)?->amount(), 'currency' => $subscription->currency, 'held' => null]);

        return $held->toBase()->concat($bundled)->values();
    }

    /** May this company use this carrier? Only carriers that are sold separately ask for anything. */
    public static function carrierOpen(Tenant $tenant, string $carrier): bool
    {
        return ! Addon::query()->where('kind', 'carrier')->where('carrier', $carrier)->where('is_active', true)->exists()
            || self::active($tenant, 'carrier')->contains(fn (array $a) => $a['addon']->carrier === $carrier);
    }

    /** An order. It waits for its payment, or starts at once when only use costs something. */
    public function order(Tenant $tenant, Addon $addon, ?string $priceType, int $quantity, string $currency, string $by): TenantAddon
    {
        $this->assertFree($tenant, $addon, $quantity);
        $price = $priceType === null ? null : ($addon->price($priceType, $currency) ?? throw new DomainRuleViolation("{$addon->name} has no such price in {$currency}."));
        $usage = $addon->price('usage', $currency);

        if ($price === null && $usage === null) {
            throw new DomainRuleViolation("{$addon->name} has no price in {$currency}.");
        }

        $held = TenantAddon::create([
            'tenant_id' => $tenant->id, 'addon_id' => $addon->id, 'source' => 'purchased', 'status' => 'pending', 'quantity' => $quantity, 'price_type' => $priceType,
            'currency' => $currency, 'amount' => $price?->amount(), 'usage_price' => $usage?->amount(), 'auto_renew' => in_array($priceType, ['monthly', 'annual'], true), 'ordered_by' => $by,
        ]);
        $this->audit->record('addon.ordered', "Ordered {$addon->name}", $held, [], ['quantity' => $quantity, 'price' => $price?->format()], $tenant);

        return $price === null ? $this->start($held) : $held;
    }

    /** For free, with a reason. */
    public function give(Tenant $tenant, Addon $addon, int $quantity, ?Carbon $until, string $reason, string $by): TenantAddon
    {
        return DB::transaction(function () use ($tenant, $addon, $quantity, $until, $reason, $by) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();
            $this->assertFree($tenant, $addon, $quantity);
            $held = $this->start(TenantAddon::create(['tenant_id' => $tenant->id, 'addon_id' => $addon->id, 'source' => 'complimentary', 'status' => 'pending', 'quantity' => $quantity, 'period_end' => $until, 'reason' => $reason, 'ordered_by' => $by]));
            $this->audit->record('addon.given', "Gave {$addon->name} for free", $held, [], ['quantity' => $quantity, 'until' => $until?->toDateString(), 'reason' => $reason], $tenant);

            return $held;
        });
    }

    public function start(TenantAddon $held): TenantAddon
    {
        if ($held->status === 'active') {
            return $held;
        }

        $held->update(['status' => 'active', 'starts_at' => now(), 'ended_at' => null, 'end_reason' => null, 'period_end' => $this->nextEnd($held, now())]);
        $this->grant($held);
        $this->audit->record('addon.started', "{$held->addon->name} is active", $held, [], ['until' => $held->period_end?->toIso8601String()], $held->tenant);

        return $held;
    }

    /** One more period. Paid too late, it begins today. */
    public function extend(TenantAddon $held): TenantAddon
    {
        $active = $held->status === 'active';
        $held->update(['status' => 'active', 'ended_at' => null, 'end_reason' => null, 'period_end' => $this->nextEnd($held, $active && $held->period_end ? $held->period_end : now()), ...($active ? [] : ['starts_at' => now()])]);
        $this->grant($held);
        $this->audit->record('addon.renewed', "{$held->addon->name} is renewed", $held, [], ['until' => $held->period_end?->toIso8601String()], $held->tenant);

        return $held;
    }

    public function end(TenantAddon $held, string $reason): void
    {
        $held->update(['status' => 'ended', 'ended_at' => now(), 'end_reason' => $reason, 'auto_renew' => false]);
        $this->audit->record('addon.ended', "{$held->addon->name} has ended", $held, [], ['reason' => $reason], $held->tenant);
    }

    public function renewal(TenantAddon $held, bool $on): void
    {
        if (! $held->isRecurring() || $held->status !== 'active') {
            throw new DomainRuleViolation('This add-on does not renew.');
        }

        $held->update(['auto_renew' => $on]);
        $this->audit->record('addon.updated', "{$held->addon->name} ".($on ? 'renews again' : 'will not renew'), $held, [], ['auto_renew' => $on], $held->tenant);
    }

    private function nextEnd(TenantAddon $held, Carbon $from): ?Carbon
    {
        return match (true) {
            $held->isRecurring() => BillingInterval::from((string) $held->price_type)->advance($from),
            $held->source === 'complimentary' && $held->period_end !== null => $held->period_end,
            $held->addon->validity_days !== null => $from->copy()->addDays($held->addon->validity_days),
            default => null,
        };
    }

    private function grant(TenantAddon $held): void
    {
        if ($held->addon->kind === 'credits') {
            $end = $held->addon->validity_days !== null ? now()->addDays($held->addon->validity_days) : ($held->source === 'complimentary' ? $held->period_end : null);
            $this->credits->grant($held->tenant, (int) $held->addon->credits * $held->quantity, $end, $held);
        }
    }

    private function assertFree(Tenant $tenant, Addon $addon, int $quantity): void
    {
        if (! $addon->isSingle()) {
            return;
        }

        if ($quantity !== 1) {
            throw new DomainRuleViolation("One {$addon->name} is enough.");
        }

        if (self::active($tenant)->contains(fn (array $a) => $a['addon']->id === $addon->id) || TenantAddon::query()->where('tenant_id', $tenant->id)->where('addon_id', $addon->id)->where('status', 'pending')->exists()) {
            throw new DomainRuleViolation("{$addon->name} is there already, or waits for its payment.");
        }
    }
}
