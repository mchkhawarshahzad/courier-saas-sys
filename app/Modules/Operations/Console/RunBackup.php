<?php

namespace App\Modules\Operations\Console;

use App\Modules\Operations\Alerts;
use App\Modules\Operations\Backups;
use Illuminate\Console\Command;
use Throwable;

class RunBackup extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Copy the database and new files to the backup disk';

    public function handle(Backups $backups, Alerts $alerts): int
    {
        try {
            $backup = $backups->run();
        } catch (Throwable $e) {
            report($e);
            $alerts->send('backup', 'The backup failed', [$e->getMessage(), 'Until this is solved, the last good copy gets older every day.']);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$backup->path}: ".number_format($backup->size / 1048576, 1)." MB, {$backup->files} new files.");

        if ($backup->problem) {
            $this->warn($backup->problem);
            $alerts->send('backup', 'Files are missing', [$backup->problem]);
        }

        return self::SUCCESS;
    }
}
