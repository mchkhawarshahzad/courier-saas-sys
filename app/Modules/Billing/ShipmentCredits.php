<?php

namespace App\Modules\Billing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Billing\Models\CreditUse;
use App\Modules\Billing\Models\ShipmentCredit;
use App\Modules\Billing\Models\TenantAddon;
use App\Tenancy\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Shipments bought in advance. Those that expire first are used first. */
class ShipmentCredits
{
    public function balance(Tenant $tenant): int
    {
        return (int) $this->open($tenant)->sum('remaining');
    }

    public function grant(Tenant $tenant, int $quantity, ?CarbonInterface $until, ?TenantAddon $from = null, ?string $note = null): ShipmentCredit
    {
        return DB::transaction(function () use ($tenant, $quantity, $until, $from, $note) {
            $this->expire($tenant);
            $lot = ShipmentCredit::create(['tenant_id' => $tenant->id, 'tenant_addon_id' => $from?->id, 'granted' => $quantity, 'remaining' => $quantity, 'expires_at' => $until]);
            $this->write($lot, $from ? 'purchase' : 'adjust', $quantity, $note);

            return $lot;
        });
    }

    /**
     * Takes one credit for each shipment, as far as they go. Runs inside the booking.
     *
     * @param  list<int>  $shipmentIds
     * @return list<int> the shipments for which nothing was left
     */
    public function use(Tenant $tenant, array $shipmentIds): array
    {
        $this->expire($tenant);
        $balance = $this->balance($tenant);
        $entries = [];

        foreach ($this->open($tenant)->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->orderBy('id')->with('tenant')->lockForUpdate()->get() as $lot) {
            $taken = array_splice($shipmentIds, 0, $lot->remaining);

            if ($taken === []) {
                break;
            }

            $lot->decrement('remaining', count($taken));

            foreach ($taken as $id) {
                $entries[] = ['tenant_id' => $tenant->id, 'credit_id' => $lot->id, 'type' => 'use', 'quantity' => -1, 'balance_after' => --$balance, 'shipment_id' => $id, 'created_at' => now()];
            }
        }

        foreach (array_chunk($entries, 500) as $chunk) {
            DB::table('shipment_credit_entries')->insert($chunk);
        }

        return $shipmentIds;
    }

    /** Takes back credits that were given by mistake. */
    public function take(Tenant $tenant, int $quantity, string $note): void
    {
        DB::transaction(function () use ($tenant, $quantity, $note) {
            $this->lock($tenant);

            if ($quantity > $this->balance($tenant)) {
                throw new DomainRuleViolation('The company does not have that many credits.');
            }

            foreach ($this->open($tenant)->orderByDesc('id')->with('tenant')->lockForUpdate()->get() as $lot) {
                $part = min($quantity, $lot->remaining);

                if ($part > 0) {
                    $lot->decrement('remaining', $part);
                    $this->write($lot, 'adjust', -$part, $note);
                    $quantity -= $part;
                }
            }
        });
    }

    public function expire(Tenant $tenant): void
    {
        DB::transaction(function () use ($tenant) {
            $this->lock($tenant);

            foreach (ShipmentCredit::query()->where('tenant_id', $tenant->id)->where('remaining', '>', 0)->where('expires_at', '<=', now())->with('tenant')->lockForUpdate()->get() as $lot) {
                $gone = $lot->remaining;
                $lot->update(['remaining' => 0]);
                $this->write($lot, 'expire', -$gone, null);
            }
        });
    }

    private function write(ShipmentCredit $lot, string $type, int $quantity, ?string $note): void
    {
        CreditUse::create(['tenant_id' => $lot->tenant_id, 'credit_id' => $lot->id, 'type' => $type, 'quantity' => $quantity, 'balance_after' => (int) $this->open($lot->tenant)->sum('remaining'), 'note' => $note, 'actor_name' => Invoicing::actor()]);
    }

    /** @return Builder<ShipmentCredit> */
    private function open(Tenant $tenant): Builder
    {
        return ShipmentCredit::query()->where('tenant_id', $tenant->id)->where('remaining', '>', 0)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** One at a time per company. It is the counter that bookings lock as well, so they wait for each other in the same order. */
    private function lock(Tenant $tenant): void
    {
        $row = ['tenant_id' => $tenant->id, 'feature' => 'shipment_credits', 'period' => 'all'];
        // Not "insert ignore": that takes a shared lock first, and two of those wait for each other for ever.
        DB::table('usage_counters')->upsert([...$row, 'used' => 0, 'created_at' => now(), 'updated_at' => now()], ['tenant_id', 'feature', 'period'], ['used' => DB::raw('used')]);
        DB::table('usage_counters')->where($row)->lockForUpdate()->first();
    }
}
