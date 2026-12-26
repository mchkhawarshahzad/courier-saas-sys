<?php

namespace App\Modules\Reports\Console;

use App\Modules\Reports\Models\ReportExport;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete report files that have expired';

    public function handle(TenantContext $context, TenantStorage $storage): int
    {
        $expired = $context->runAsPlatform(fn () => ReportExport::query()->with('tenant')->whereNotNull('expires_at')->where('expires_at', '<', now())->limit(1000)->get());

        foreach ($expired as $export) {
            /** @var Tenant $tenant */
            $tenant = $export->tenant;
            $context->run($tenant, fn () => DB::transaction(function () use ($export, $storage) {
                $file = $export->file;
                $export->delete();

                if ($file) {
                    $storage->delete($file);
                }
            }));
        }

        $this->components->info("Deleted {$expired->count()} expired exports.");

        return self::SUCCESS;
    }
}
