<?php

namespace App\Modules\RiderApp\Console;

use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Models\RiderLocation;
use App\Modules\RiderApp\Models\RiderUpload;
use App\Modules\RiderApp\Track;
use App\Modules\RiderApp\Uploads;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneRiderApp extends Command
{
    protected $signature = 'rider-app:prune';

    protected $description = 'Delete old locations of riders and files that no delivery ever used';

    public function handle(TenantContext $context, TenantStorage $storage): int
    {
        // In small steps, so phones that send new points never wait long.
        do {
            $deleted = $context->runAsPlatform(fn () => RiderLocation::query()->where('recorded_at', '<', now()->subDays(Track::KEEP_DAYS))->limit(5000)->delete());
        } while ($deleted === 5000);

        $files = 0;
        $context->runAsPlatform(fn () => RiderUpload::query()->with('tenant', 'file')->where('created_at', '<', now()->subDays(Uploads::KEEP_DAYS))->chunkById(500, function ($uploads) use ($context, $storage, &$files) {
            foreach ($uploads as $upload) {
                /** @var Tenant $tenant */
                $tenant = $upload->tenant;
                $context->run($tenant, function () use ($upload, $storage, &$files) {
                    // Staff have not decided about its delivery yet.
                    if ($upload->used_at === null && RiderAction::query()->where('rider_id', $upload->rider_id)->where('status', 'refused')->where(fn ($q) => $q->where('payload->signature', $upload->uuid)->orWhere('payload->photo', $upload->uuid))->exists()) {
                        return;
                    }

                    DB::transaction(function () use ($upload, $storage, &$files) {
                        $file = $upload->used_at === null ? $upload->file : null;
                        $upload->delete();

                        if ($file) {
                            $storage->delete($file);
                            $files++;
                        }
                    });
                });
            }
        }));
        $this->components->info("Deleted old locations and {$files} unused files.");

        return self::SUCCESS;
    }
}
