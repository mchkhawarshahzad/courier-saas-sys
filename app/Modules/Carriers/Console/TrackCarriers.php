<?php

namespace App\Modules\Carriers\Console;

use App\Modules\Carriers\CarrierCatalogue;
use App\Modules\Carriers\TrackCarrier;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TrackCarriers extends Command
{
    protected $signature = 'carriers:track';

    protected $description = 'Ask carriers where our parcels are, and point out bookings that never got an answer';

    public function handle(TenantContext $context): int
    {
        // The request that was booking is gone. The carrier may have booked, so nobody guesses.
        DB::table('carrier_shipments')->where('state', 'booking')->where('updated_at', '<', now()->subMinutes(5))
            ->update(['state' => 'unsure', 'problem' => 'The booking was interrupted before the carrier answered.', 'updated_at' => now()]);

        $rows = DB::table('carrier_shipments as h')->join('carrier_accounts as a', 'a.id', '=', 'h.account_id')->where('h.state', 'booked')->where('a.is_active', true)->whereIn('a.carrier', CarrierCatalogue::able('tracking'))
            ->where(fn ($q) => $q->whereNull('h.asked_at')->orWhere('h.asked_at', '<', now()->subMinutes(30)))->orderByRaw('h.asked_at IS NOT NULL')->orderBy('h.asked_at')->limit(2000)->get(['h.id', 'h.tenant_id']);
        $tenants = $context->runAsPlatform(fn () => Tenant::query()->findMany($rows->pluck('tenant_id')->unique()->all())->keyBy('id'));

        foreach ($rows as $row) {
            // Not returned: a job is queued when its handle is dropped, and that must happen while the company is known.
            $context->run($tenants[$row->tenant_id], function () use ($row) {
                TrackCarrier::dispatch($row->id);
            });
        }

        return self::SUCCESS;
    }
}
