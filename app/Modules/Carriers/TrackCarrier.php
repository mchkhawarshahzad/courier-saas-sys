<?php

namespace App\Modules\Carriers;

use App\Modules\Carriers\Models\CarrierShipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class TrackCarrier implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private readonly int $handoverId)
    {
        $this->onQueue('integrations');
    }

    public function handle(CarrierProgress $progress): void
    {
        $handover = CarrierShipment::query()->where('state', 'booked')->find($this->handoverId);
        $handover === null || ! $handover->account->is_active || $progress->sync($handover);
    }
}
