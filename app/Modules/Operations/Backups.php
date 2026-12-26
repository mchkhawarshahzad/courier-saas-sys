<?php

namespace App\Modules\Operations;

use App\Modules\Operations\Models\Backup;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Copies of the database and of the files of companies. What is needed to restore
 * lies next to each copy, because the table that lists them may be what was lost.
 */
class Backups
{
    /** What the copy must add up to. Rows of these are only ever added. */
    private const TOTALS = ['journal_entries' => 'COUNT(*)', 'journal_lines' => 'COALESCE(SUM(debit), 0)', 'platform_payments' => 'COALESCE(SUM(amount), 0)', 'shipments' => 'COUNT(*)', 'shipment_events' => 'COUNT(*)'];

    public function __construct(private readonly TenantContext $context) {}

    public function run(): Backup
    {
        return Cache::lock('backup', 6 * 3600)->get(fn () => $this->copy()) ?: throw new RuntimeException('Another backup is running.');
    }

    private function copy(): Backup
    {
        // The server went away in the middle of these.
        Backup::query()->where('state', 'running')->update(['state' => 'failed', 'problem' => 'It was stopped before it was done.', 'finished_at' => now()]);
        $disk = (string) config('backup.disk');
        $password = (string) config('backup.password');
        $backup = Backup::create(['disk' => $disk, 'state' => 'running', 'is_encrypted' => $password !== '']);
        $folder = $this->folder();

        try {
            $contents = $this->totals();
            $this->dump("{$folder}/copy.gz");

            // Work goes on meanwhile, so the copy adds up to something from the first number to the second.
            foreach ($this->totals($contents) as $table => $after) {
                $contents[$table]['after'] = $after['total'];
            }

            $file = "{$folder}/copy.gz";

            if ($password !== '') {
                Sealed::seal($file, $file = "{$folder}/copy.sealed", $password);
            }

            $path = 'database/'.now()->format('Y-m-d-His')."-{$backup->ulid}.sql.gz".($password !== '' ? '.sealed' : '');
            $size = (int) filesize($file);
            $manifest = ['path' => $path, 'size' => $size, 'checksum' => hash_file('sha256', $file), 'is_encrypted' => $password !== '', 'made_at' => now()->toIso8601String(), 'migration' => DB::table('migrations')->max('migration'), 'contents' => $contents];
            $this->put($path, $file);
            $this->disk()->put("{$path}.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            if ($this->disk()->size($path) !== $size || $this->disk()->get("{$path}.json") === null) {
                throw new RuntimeException('The copy did not arrive whole on the backup disk.');
            }

            [$files, $bytes, $missing] = config('backup.files') ? $this->files() : [0, 0, 0];
            $backup->update(['state' => 'done', 'path' => $path, 'size' => $size, 'checksum' => $manifest['checksum'], 'contents' => $contents, 'files' => $files, 'files_size' => $bytes,
                'problem' => $missing ? "{$missing} files are listed in the database but were not found on the disk." : null, 'finished_at' => now()]);
            $this->prune();
        } catch (Throwable $e) {
            $backup->update(['state' => 'failed', 'problem' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);

            throw $e;
        } finally {
            File::deleteDirectory($folder);
        }

        return $backup;
    }

    /** @return list<string> paths of the copies on the disk, the newest first */
    public function copies(): array
    {
        $paths = array_values(array_filter($this->disk()->files('database'), fn ($p) => ! str_ends_with($p, '.json')));
        rsort($paths);

        return $paths;
    }

    /**
     * Restores a copy into an empty database. Never into one that holds anything.
     *
     * @return array<string, mixed> what is known about the copy
     */
    public function restore(string $path, string $database): array
    {
        $manifest = json_decode((string) $this->disk()->get("{$path}.json"), true);

        if (! is_array($manifest)) {
            throw new RuntimeException("There is no description next to {$path}.");
        }

        if (! preg_match('/^[A-Za-z0-9_]{1,64}\z/', $database)) {
            throw new RuntimeException('The name of the database is not valid.');
        }

        DB::statement("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        if (DB::table('information_schema.tables')->where('table_schema', $database)->exists()) {
            throw new RuntimeException("The database {$database} is not empty. Name an empty one, or one that does not exist.");
        }

        $folder = $this->folder();

        try {
            $file = "{$folder}/copy";
            $source = $this->disk()->readStream($path) ?? throw new RuntimeException("{$path} is not on the backup disk.");
            file_put_contents($file, $source);

            // Before a single statement runs.
            if (! hash_equals((string) $manifest['checksum'], (string) hash_file('sha256', $file))) {
                throw new RuntimeException('The backup is damaged: its checksum is not the one it had when it was made.');
            }

            if ($manifest['is_encrypted']) {
                Sealed::unseal($file, $file = "{$folder}/copy.gz", (string) config('backup.password'));
            }

            $this->shell('gunzip --stdout "$BACKUP_FILE" | mysql '.$this->connection().' '.escapeshellarg($database), ['BACKUP_FILE' => $file]);
        } finally {
            File::deleteDirectory($folder);
        }

        return $manifest;
    }

    /** Files of companies that are missing on their disk come back from the copy. */
    public function restoreFiles(): int
    {
        $target = Storage::disk(config('tenancy.disk'));
        $count = 0;
        StoredFile::query()->withoutGlobalScopes()->orderBy('id')->chunkById(500, function ($files) use ($target, &$count) {
            foreach ($files as $file) {
                if (! $target->exists($file->path) && ($stream = $this->disk()->readStream("files/{$file->path}"))) {
                    $target->writeStream($file->path, $stream);
                    $count++;
                }
            }
        });

        return $count;
    }

    /**
     * @param  array<string, array{until: int, total: string}>|null  $until
     * @return array<string, array{until: int, total: string}>
     */
    public function totals(?array $until = null): array
    {
        $totals = [];

        foreach (self::TOTALS as $table => $sum) {
            $last = $until ? (int) $until[$table]['until'] : (int) DB::table($table)->max('id');
            $totals[$table] = ['until' => $last, 'total' => (string) DB::table($table)->where('id', '<=', $last)->selectRaw("{$sum} AS n")->value('n')];
        }

        return $totals;
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('backup.disk'));
    }

    private function dump(string $to): void
    {
        // Sessions and caches are worthless later, but their tables must exist.
        $database = escapeshellarg((string) DB::getDatabaseName());
        $options = $this->connection().' --single-transaction --quick --no-tablespaces --routines --triggers --hex-blob --set-gtid-purged=OFF --default-character-set=utf8mb4';
        $skip = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches'];
        $ignored = implode(' ', array_map(fn ($t) => '--ignore-table='.escapeshellarg(DB::getDatabaseName().'.'.$t), $skip));
        $this->shell("{ mysqldump {$options} {$ignored} {$database} && mysqldump {$options} --no-data {$database} ".implode(' ', $skip).'; } | gzip --fast > "$BACKUP_FILE"', ['BACKUP_FILE' => $to]);
    }

    /** @param  array<string, string>  $env */
    private function shell(string $command, array $env): void
    {
        // The password goes through the environment: arguments are visible to every user of the server.
        $result = Process::timeout(6 * 3600)->env([...$env, 'MYSQL_PWD' => (string) config('database.connections.mysql.password')])->run(['bash', '-c', "set -o pipefail; {$command}"]);

        if ($result->failed()) {
            throw new RuntimeException('MySQL said: '.mb_substr(trim($result->errorOutput()) ?: "exit code {$result->exitCode()}", 0, 1000));
        }
    }

    private function connection(): string
    {
        $c = config('database.connections.mysql');

        return ($c['unix_socket'] ?? '') !== '' ? '--socket='.escapeshellarg($c['unix_socket']).' --user='.escapeshellarg($c['username'])
            : '--host='.escapeshellarg($c['host']).' --port='.escapeshellarg((string) $c['port']).' --user='.escapeshellarg($c['username']);
    }

    /**
     * Copies what is new. A file never changes after it was stored, so its name is enough.
     *
     * @return array{0: int, 1: int, 2: int} copied, bytes, missing
     */
    private function files(): array
    {
        $from = Storage::disk(config('tenancy.disk'));
        $here = array_fill_keys($this->disk()->allFiles('files'), true);
        $wanted = [];
        $copied = $bytes = $missing = 0;
        $this->context->runAsPlatform(function () use ($from, $here, &$wanted, &$copied, &$bytes, &$missing) {
            StoredFile::query()->orderBy('id')->select(['id', 'path', 'size'])->chunkById(1000, function ($files) use ($from, $here, &$wanted, &$copied, &$bytes, &$missing) {
                foreach ($files as $file) {
                    $to = "files/{$file->path}";
                    $wanted[$to] = true;

                    if (isset($here[$to])) {
                        continue;
                    }

                    $stream = $from->exists($file->path) ? $from->readStream($file->path) : null;

                    if ($stream && $this->disk()->writeStream($to, $stream)) {
                        $copied++;
                        $bytes += (int) $file->size;
                    } elseif (StoredFile::query()->whereKey($file->id)->exists()) {
                        $missing++;
                    }
                }
            });
        });
        $this->forget(array_keys(array_diff_key($here, $wanted)));

        return [$copied, $bytes, $missing];
    }

    /**
     * Files that were deleted stay for as long as database copies that know them.
     *
     * @param  list<string>  $gone
     */
    private function forget(array $gone): void
    {
        $seen = json_decode((string) $this->disk()->get('deleted-files.json'), true) ?: [];
        $list = [];
        $limit = now()->subDays((int) config('backup.keep_days') + 7 * (int) config('backup.keep_weeks'));

        foreach ($gone as $path) {
            $since = $seen[$path] ?? now()->toDateString();
            Carbon::parse($since)->lt($limit) ? $this->disk()->delete($path) : $list[$path] = $since;
        }

        $this->disk()->put('deleted-files.json', json_encode($list, JSON_THROW_ON_ERROR));
    }

    /** Every copy of the last days, then one a week. The newest is never deleted. */
    private function prune(): void
    {
        $days = now()->subDays((int) config('backup.keep_days'));
        $weeks = $days->copy()->subWeeks((int) config('backup.keep_weeks'));
        $kept = [];

        $newest = Backup::query()->where('state', 'done')->max('id');

        foreach (Backup::query()->where('state', 'done')->where('id', '!=', $newest)->oldest('id')->get() as $backup) {
            /** @var Backup $backup */
            $at = $backup->finished_at ?? now();
            $week = $at->format('o-W');

            if ($at->gte($days) || ($at->gte($weeks) && ! isset($kept[$week]))) {
                $kept[$week] = true;

                continue;
            }

            if ($backup->disk === config('backup.disk')) {
                $this->disk()->delete([$backup->path, "{$backup->path}.json"]);
            }

            $backup->update(['state' => 'pruned']);
        }

        Backup::query()->whereIn('state', ['pruned', 'failed'])->where('created_at', '<', now()->subYear())->delete();
    }

    private function put(string $path, string $file): void
    {
        $stream = fopen($file, 'rb');

        if (! $stream || ! $this->disk()->writeStream($path, $stream)) {
            throw new RuntimeException('The backup disk refused the copy.');
        }

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    /** Readable by this user only: a copy holds everything. */
    private function folder(): string
    {
        $folder = storage_path('app/backup-'.bin2hex(random_bytes(6)));
        mkdir($folder, 0700, true);

        return $folder;
    }
}
