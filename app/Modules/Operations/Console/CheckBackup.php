<?php

namespace App\Modules\Operations\Console;

use App\Modules\Operations\Alerts;
use App\Modules\Operations\Backups;
use App\Modules\Operations\Models\Backup;
use App\Modules\Operations\RestoreCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A copy that was never restored is only a hope. */
class CheckBackup extends Command
{
    protected $signature = 'backup:check';

    protected $description = 'Restore the newest copy into a database of its own, check books and files, and drop it';

    public function handle(Backups $backups, RestoreCheck $check, Alerts $alerts): int
    {
        $backup = Backup::query()->where('state', 'done')->latest('id')->first();

        if (! $backup) {
            $this->error('There is no copy to check.');

            return self::FAILURE;
        }

        $database = config('backup.check_database') ?: DB::getDatabaseName().'_check';
        $ours = ! DB::table('information_schema.tables')->where('table_schema', $database)->exists();

        try {
            $result = $check->run($database, $backups->restore((string) $backup->path, $database));
            $text = $result['problems'] === [] ? "Restored and complete: {$result['companies']} companies, {$result['files']} files." : implode(' ', array_slice($result['problems'], 0, 5));
            $good = $result['problems'] === [];
        } catch (Throwable $e) {
            report($e);
            [$text, $good] = [$e->getMessage(), false];
        } finally {
            // Only what this check filled itself.
            if ($ours) {
                DB::statement("DROP DATABASE IF EXISTS `{$database}`");
            }
        }

        $backup->update(['checked_at' => $good ? now() : null, 'check_result' => mb_substr($text, 0, 500)]);
        $good ? $this->info($text) : $this->error($text);

        if (! $good) {
            $alerts->send('backup-check', 'A backup did not pass the trial restore', [$text]);
        }

        return $good ? self::SUCCESS : self::FAILURE;
    }
}
