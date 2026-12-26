<?php

namespace Tests\Feature;

use App\Modules\Operations\Models\Backup;
use App\Modules\Operations\Notifications\SystemAlert;
use App\Modules\Operations\Sealed;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\Finance;
use Tests\TestCase;

/** Real copies with mysqldump, restored into a real database. */
class BackupTest extends TestCase
{
    use DatabaseTruncation, Finance;

    private Tenant $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        Storage::fake('backups');
        $this->t = $this->tenant('safe');
        $branch = $this->branch($this->t, 'LHE');
        $this->rates($this->t);
        $this->cashOf($this->t, $branch, $this->rider($this->t, $branch), ['cod_amount' => '900']);
        $this->in($this->t, fn () => app(TenantStorage::class)->store(UploadedFile::fake()->image('x.png'), 'proofs'));
        config(['backup.password' => 'a long and secret text']);
    }

    protected function tearDown(): void
    {
        DB::statement('DROP DATABASE IF EXISTS `'.$this->spare().'`');
        $this->truncateDatabaseTables(); // committed rows must not reach the tests after this one
        parent::tearDown();
    }

    private function spare(): string
    {
        return DB::getDatabaseName().'_spare';
    }

    public function test_a_copy_is_restored_into_an_empty_database_with_right_books_and_all_files(): void
    {
        $this->artisan('backup:run')->assertSuccessful();
        $backup = Backup::query()->sole();
        $this->assertSame(['done', true, 1], [$backup->state, $backup->is_encrypted, $backup->files]);
        $raw = Storage::disk('backups')->get($backup->path);
        $this->assertStringNotContainsString('Rafiq', $raw);
        $this->assertStringNotContainsString("\x1f\x8b", substr($raw, 0, 2));

        $this->artisan('backup:restore', ['file' => 'latest', '--into' => $this->spare()])->expectsOutputToContain('The books and the files are complete.')->assertSuccessful();
        $count = fn (string $table) => [DB::table($table)->count(), DB::table($this->spare().'.'.$table)->count()];
        foreach (['shipments', 'journal_lines', 'users', 'tenants', 'shipment_events'] as $table) {
            [$here, $there] = $count($table);
            $this->assertGreaterThan(0, $here);
            $this->assertSame($here, $there, $table);
        }

        // Never over something that is there.
        $this->artisan('backup:restore', ['file' => 'latest', '--into' => $this->spare()])->expectsOutputToContain('is not empty')->assertFailed();
        $this->artisan('backup:restore', ['file' => 'latest', '--into' => DB::getDatabaseName()])->expectsOutputToContain('is not empty')->assertFailed();

        // A lost file comes back.
        $disk = Storage::disk(config('tenancy.disk'));
        [$path] = $disk->allFiles("tenants/{$this->t->ulid}/proofs");
        $before = $disk->get($path);
        $disk->delete($path);
        $this->artisan('backup:restore', ['--files' => true])->assertSuccessful();
        $this->assertSame($before, $disk->get($path));

        // The second night copies nothing twice.
        $this->artisan('backup:run')->assertSuccessful();
        $this->assertSame(0, Backup::query()->latest('id')->first()->files);
    }

    public function test_the_weekly_trial_finds_a_damaged_copy_wrong_books_and_a_missing_file(): void
    {
        $this->artisan('backup:run')->assertSuccessful();
        $this->artisan('backup:check')->assertSuccessful();
        $backup = Backup::query()->sole();
        $this->assertNotNull($backup->checked_at);
        $this->assertFalse(DB::table('information_schema.tables')->where('table_schema', DB::getDatabaseName().'_check')->exists());

        $disk = Storage::disk('backups');
        [$file] = $disk->allFiles('files');
        $disk->delete($file);
        $this->artisan('backup:check')->expectsOutputToContain('is not in the backup')->assertFailed();
        $this->assertNull($backup->fresh()->checked_at);
        Notification::assertSentTimes(SystemAlert::class, 0);
        $this->artisan('backup:run')->assertSuccessful();
        $backup = Backup::query()->latest('id')->first();

        $good = $disk->get($backup->path);
        $bad = $good;
        $bad[intdiv(strlen($bad), 2)] = $bad[intdiv(strlen($bad), 2)] === 'a' ? 'b' : 'a';
        $disk->put($backup->path, $bad);
        $this->artisan('backup:check')->expectsOutputToContain('The backup is damaged')->assertFailed();

        // Somebody who also corrects the checksum still cannot get past the seal.
        $manifest = json_decode($disk->get("{$backup->path}.json"), true);
        $disk->put("{$backup->path}.json", json_encode(['checksum' => hash('sha256', $bad)] + $manifest));
        $this->artisan('backup:check')->expectsOutputToContain('damaged')->assertFailed();
        config(['backup.password' => 'something else']);
        $disk->put($backup->path, $good);
        $disk->put("{$backup->path}.json", json_encode($manifest));
        $this->artisan('backup:check')->expectsOutputToContain('password is wrong')->assertFailed();
        config(['backup.password' => 'a long and secret text']);

        // Books that were changed behind the back of the ledger.
        DB::table('journal_lines')->orderBy('id')->limit(1)->update(['debit' => '1.0000']);
        $this->artisan('backup:run')->assertSuccessful();
        $this->artisan('backup:check')->expectsOutputToContain('safe:')->assertFailed();
    }

    public function test_a_failed_copy_is_told_and_old_copies_go(): void
    {
        $admin = $this->admin();
        config(['database.connections.mysql.password' => 'wrong', 'backup.files' => false]);
        $this->artisan('backup:run')->assertFailed();
        Notification::assertSentTo($admin, SystemAlert::class);
        $this->assertSame('failed', Backup::query()->sole()->state);
        $this->assertStringNotContainsString('wrong', Backup::query()->sole()->problem);
        config(['database.connections.mysql.password' => env('DB_PASSWORD', '')]);

        $disk = Storage::disk('backups');
        foreach ([1, 13, 20, 21, 27, 60, 100] as $days) {
            $disk->put("database/{$days}", 'x');
            Backup::create(['disk' => 'backups', 'state' => 'done', 'path' => "database/{$days}", 'finished_at' => now()->startOfWeek()->addDays(2)->subDays($days)]);
        }
        $this->artisan('backup:run')->assertSuccessful();
        $left = Backup::query()->where('state', 'done')->count();
        $this->assertCount($left * 1 + 1, $disk->files('database'), 'Each copy that is listed is there, the new one with its description.');
        $this->assertFalse($disk->exists('database/100'));
        $this->assertTrue($disk->exists('database/1'));
        $this->assertLessThan(8, $left);
    }

    public function test_a_sealed_file_opens_only_whole_and_with_its_password(): void
    {
        $name = tempnam(sys_get_temp_dir(), 'seal');
        foreach ([0, 10, 1048576, 2500000] as $size) {
            file_put_contents($name, $size ? random_bytes($size) : '');
            Sealed::seal($name, "{$name}.s", 'one');
            Sealed::unseal("{$name}.s", "{$name}.o", 'one');
            $this->assertSame(hash_file('sha256', $name), hash_file('sha256', "{$name}.o"));
        }
        // Cut off exactly between two pieces.
        file_put_contents("{$name}.s", substr(file_get_contents("{$name}.s"), 0, SODIUM_CRYPTO_PWHASH_SALTBYTES + 24 + 2 * (1048576 + 17)));
        try {
            Sealed::unseal("{$name}.s", "{$name}.o", 'one');
            $this->fail('The end was missing.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('end', $e->getMessage());
        } finally {
            array_map(unlink(...), glob("{$name}*"));
        }
    }
}
