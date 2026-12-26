<?php

namespace App\Modules\Operations\Console;

use App\Modules\Operations\Backups;
use App\Modules\Operations\RestoreCheck;
use Illuminate\Console\Command;
use Throwable;

class RestoreBackup extends Command
{
    protected $signature = 'backup:restore {file? : a path on the backup disk; without it, the copies are listed}
        {--into= : an empty database, or one that does not exist yet}
        {--files : also bring back files of companies that are missing on their disk}';

    protected $description = 'Restore a copy of the database into an empty database, and check it';

    public function handle(Backups $backups, RestoreCheck $check): int
    {
        if ($this->option('files') && ! $this->argument('file')) {
            $this->info("{$backups->restoreFiles()} files came back.");

            return self::SUCCESS;
        }

        if (! $this->argument('file') || ! $this->option('into')) {
            $this->line(implode("\n", $backups->copies()) ?: 'There are no copies on the backup disk.');
            $this->line('');
            $this->line('php artisan backup:restore <copy> --into=<empty database>');

            return self::INVALID;
        }

        $file = (string) $this->argument('file');
        $database = (string) $this->option('into');

        try {
            $manifest = $backups->restore($file === 'latest' ? ($backups->copies()[0] ?? 'nothing') : $file, $database);
            $result = $check->run($database, $manifest);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Restored the copy of {$manifest['made_at']} into {$database}: {$result['companies']} companies, {$result['files']} files.");

        foreach ($result['problems'] as $problem) {
            $this->warn($problem);
        }

        $this->line($result['problems'] === [] ? 'The books and the files are complete.' : 'Look at these before you use it.');
        $this->line("To use it: set DB_DATABASE={$database} in .env, then run php artisan optimize && php artisan queue:restart".($result['files'] ? ' && php artisan backup:restore --files' : ''));

        return $result['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
