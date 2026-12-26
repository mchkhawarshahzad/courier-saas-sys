<?php

namespace App\Modules\Operations;

use App\Modules\Finance\LedgerAudit;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Reads a restored database and says whether it can be trusted. */
class RestoreCheck
{
    public function __construct(private readonly TenantContext $context, private readonly Backups $backups) {}

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{problems: list<string>, companies: int, files: int}
     */
    public function run(string $database, array $manifest): array
    {
        $live = DB::getDatabaseName();
        $this->use($database);

        try {
            $problems = [];

            foreach ($this->backups->totals($manifest['contents']) as $table => $now) {
                ['total' => $from, 'after' => $to] = $manifest['contents'][$table];

                if (bccomp($now['total'], $from, 4) < 0 || bccomp($now['total'], $to, 4) > 0) {
                    $problems[] = "{$table} adds up to {$now['total']} and not to {$from}.";
                }
            }

            if (DB::table('migrations')->max('migration') !== $manifest['migration']) {
                $problems[] = 'The list of migrations is not complete.';
            }

            $companies = 0;
            $files = 0;
            $this->context->runAsPlatform(function () use (&$problems, &$companies, &$files) {
                foreach (Tenant::query()->whereNull('purged_at')->orderBy('id')->cursor() as $tenant) {
                    $companies++;

                    foreach ($this->context->run($tenant, fn () => app()->make(LedgerAudit::class)->run()) as $check) {
                        foreach (array_slice($check['problems'], 0, 5) as $problem) {
                            $problems[] = "{$tenant->slug}: {$problem}";
                        }
                    }

                    app()->forgetScopedInstances();
                    app()->instance(TenantContext::class, $this->context);
                }

                if (config('backup.files')) {
                    $here = array_fill_keys($this->backups->disk()->allFiles('files'), true);
                    StoredFile::query()->select(['id', 'path', 'size'])->chunkById(1000, function ($rows) use ($here, &$problems, &$files) {
                        foreach ($rows as $row) {
                            $files++;

                            if (! isset($here["files/{$row->path}"])) {
                                $problems[] = "The file {$row->path} is not in the backup.";
                            } elseif ($this->backups->disk()->size("files/{$row->path}") !== (int) $row->size) {
                                $problems[] = "The file {$row->path} has the wrong size in the backup.";
                            }
                        }
                    });
                }
            });

            return ['problems' => $problems, 'companies' => $companies, 'files' => $files];
        } finally {
            $this->use($live);
        }
    }

    private function use(string $database): void
    {
        config(['database.connections.mysql.database' => $database]);
        DB::purge('mysql');
    }
}
