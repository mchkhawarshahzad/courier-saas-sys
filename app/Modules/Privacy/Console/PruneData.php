<?php

namespace App\Modules\Privacy\Console;

use App\Modules\Privacy\Retention;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class PruneData extends Command
{
    protected $signature = 'data:prune {--company= : only this short name}';

    protected $description = 'Delete what companies no longer keep';

    public function handle(TenantContext $context, Retention $retention): int
    {
        $failed = false;
        $context->enterPlatform();
        Tenant::query()->whereNull('purged_at')->when($this->option('company'), fn ($q, $slug) => $q->where('slug', $slug))->chunkById(100, function ($tenants) use ($context, $retention, &$failed) {
            foreach ($tenants as $tenant) {
                try {
                    $done = $context->run($tenant, fn () => $retention->clean());

                    if ($done !== []) {
                        $this->line("{$tenant->slug}: ".implode(', ', array_map(fn ($n, $what) => "{$n} {$what}", $done, array_keys($done))));
                    }
                } catch (Throwable $e) {
                    // One company with a problem must not keep the data of all others.
                    report($e);
                    $failed = true;
                }
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
