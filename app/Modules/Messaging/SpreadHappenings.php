<?php

namespace App\Modules\Messaging;

use App\Modules\Api\Webhooks;
use App\Modules\Messaging\Models\Happening;
use App\Modules\Shops\ShopOrders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Turns what happened in one company into messages and webhook calls, each written once and sent by its own job. */
class SpreadHappenings implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const STEP = 100;

    public int $tries = 3;

    public int $uniqueFor = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly int $tenantId)
    {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(MessageWriter $writer, Webhooks $webhooks, ShopOrders $shops): void
    {
        do {
            // Another worker takes the ones after these.
            $count = DB::transaction(function () use ($writer, $webhooks, $shops) {
                $found = Happening::query()->whereNull('spread_at')->orderBy('id')->limit(self::STEP)->lock('for update skip locked')->get();

                if ($found->isNotEmpty()) {
                    $writer->write($found);
                    $webhooks->write($found);
                    $shops->write($found);
                    Happening::query()->whereKey($found->modelKeys())->update(['spread_at' => now()]);
                }

                return $found->count();
            }, attempts: 3);
        } while ($count === self::STEP);
    }
}
