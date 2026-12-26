<?php

namespace Tests\Feature;

use App\Core\Audit\AuditLog;
use App\Core\Audit\AuditLogger;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\SupportAccessGrant;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Exceptions\MissingTenantContext;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
        $this->a = $this->tenant('alpha');
        $this->b = $this->tenant('beta');
    }

    /** Finds new tables and models by itself, so later phases are covered without editing this test. */
    public function test_every_table_with_a_tenant_id_has_a_guarded_model_or_a_stated_reason(): void
    {
        $exempt = [
            'tenant_domains' => 'read to find the tenant',
            'account_tokens' => 'also serves platform admins; AccountTokens always filters by tenant',
            'audit_logs' => 'has its own scope because platform rows have no tenant',
            'role_permissions' => 'join table with composite foreign keys',
            'branch_user' => 'join table with composite foreign keys',
            'tracking_sequences' => 'counter; TrackingNumbers takes the tenant from the context',
            'ledger_heads' => 'counter; Ledger takes the tenant from the context',
            'usage_counters' => 'counter; Entitlements takes the tenant as an argument',
            'shipment_request_items' => 'join table with composite foreign keys',
            'rider_zone' => 'join table with composite foreign keys',
            'return_items' => 'join table with composite foreign keys',
            'idempotency_keys' => 'belongs to an API key; Idempotent always filters by it',
            'api_request_logs' => 'written by ApiAccess for the key in use; PortalApiController filters by tenant and merchant',
            'message_optouts' => 'MessageWriter and HookController name the tenant themselves',
            'message_rules' => 'MessageWriter and NotificationController name the tenant themselves',
            'message_preferences' => 'User names the tenant itself',
            'tenant_usage_days' => 'daily numbers for the platform; written by usage:record, and no company screen reads it',
            'platform_costs' => 'costs of the platform; tenant_id only says which company caused one, and no company screen reads it',
            'role_user' => 'join table with composite foreign keys',
        ];
        $guarded = collect(File::allFiles(app_path()))
            ->map(fn ($file) => 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
            ->filter(fn ($class) => class_exists($class) && ! (new \ReflectionClass($class))->isAbstract() && in_array(BelongsToTenant::class, class_uses_recursive($class), true))
            ->map(fn ($class) => (new $class)->getTable());

        foreach (Schema::getTables(DB::getDatabaseName()) as $table) {
            if (Schema::hasColumn($table['name'], 'tenant_id') && ! isset($exempt[$table['name']])) {
                $this->assertContains($table['name'], $guarded, "{$table['name']} has a tenant_id but no model using BelongsToTenant.");
            }
        }
    }

    public function test_queries_without_a_context_throw(): void
    {
        foreach ([User::class, Role::class, AuditLog::class, StoredFile::class, SupportAccessGrant::class] as $model) {
            try {
                $model::query()->count();
                $this->fail("{$model} was readable without a tenant.");
            } catch (MissingTenantContext) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_reads_updates_and_deletes_stay_inside_the_tenant(): void
    {
        $other = $this->owner($this->b);

        $this->in($this->a, function () use ($other) {
            $this->assertNull(User::query()->find($other->id));
            $this->assertSame(1, User::query()->count());
            $this->assertSame(0, User::query()->whereKey($other->id)->update(['name' => 'Changed']));
            $this->assertSame(0, Role::query()->where('tenant_id', $this->b->id)->delete());
            $this->assertSame(0, User::query()->where('id', 0)->orWhere('tenant_id', $this->b->id)->count(), 'An OR must not escape the scope.');
        });
        $this->assertSame($other->name, $this->owner($this->b)->name);
    }

    public function test_writes_across_tenants_throw(): void
    {
        $other = $this->owner($this->b);
        $attempts = [
            fn () => User::create(['tenant_id' => $this->b->id, 'name' => 'X', 'email' => 'x@x.example']),
            fn () => $other->forceFill(['name' => 'X'])->save(),
            fn () => $other->delete(),
            fn () => User::query()->first()->forceFill(['tenant_id' => $this->b->id])->save(),
        ];

        foreach ($attempts as $i => $attempt) {
            try {
                $this->in($this->a, $attempt);
                $this->fail("Attempt {$i} was allowed.");
            } catch (CrossTenantAccess) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_mysql_rejects_cross_tenant_references_in_raw_sql(): void
    {
        $userA = $this->owner($this->a);
        $roleB = $this->in($this->b, fn () => Role::query()->first());

        foreach ([$this->a->id, $this->b->id] as $claimed) {
            try {
                DB::table('role_user')->insert(['tenant_id' => $claimed, 'role_id' => $roleB->id, 'user_id' => $userA->id]);
                $this->fail('MySQL accepted a role from another tenant.');
            } catch (QueryException $e) {
                $this->assertSame('23000', $e->getCode());
            }
        }

        $fileB = $this->in($this->b, fn () => StoredFile::create(['kind' => 'logo', 'path' => 'x', 'original_name' => 'x', 'mime_type' => 'image/png', 'size' => 1]));
        $this->expectException(QueryException::class);
        DB::table('tenants')->where('id', $this->a->id)->update(['logo_file_id' => $fileB->id]);
    }

    public function test_urls_of_another_tenants_records_are_not_found(): void
    {
        $userB = $this->owner($this->b);
        $roleB = $this->in($this->b, fn () => Role::query()->where('key', 'cashier')->first());
        $grantB = $this->in($this->b, fn () => SupportAccessGrant::create(['platform_admin_id' => $this->admin()->id, 'access_level' => 'full', 'reason' => 'x', 'requested_minutes' => 30, 'status' => 'requested']));
        $this->signIn($this->a, $this->owner($this->a));

        foreach ([['get', "/app/staff/{$userB->ulid}"], ['put', "/app/staff/{$userB->ulid}"], ['put', "/app/staff/{$userB->ulid}/active"], ['post', "/app/staff/{$userB->ulid}/invite"],
            ['get', "/app/roles/{$roleB->ulid}"], ['put', "/app/roles/{$roleB->ulid}"], ['delete', "/app/roles/{$roleB->ulid}"], ['post', "/app/support-access/{$grantB->ulid}"]] as [$method, $path]) {
            $this->call_($method, $this->url($this->a, $path))->assertNotFound();
        }
    }

    public function test_a_role_of_another_tenant_cannot_be_assigned(): void
    {
        $roleB = $this->in($this->b, fn () => Role::query()->where('key', 'cashier')->first());
        $this->signIn($this->a, $this->owner($this->a));
        $this->call_('post', $this->url($this->a, '/app/staff'), ['name' => 'New', 'email' => 'new@a.example', 'roles' => [$roleB->ulid]])->assertSessionHas('error');
        $this->assertSame(1, $this->in($this->a, fn () => User::query()->count()));
    }

    public function test_lists_and_search_show_only_own_records(): void
    {
        $this->signIn($this->a, $this->owner($this->a));
        $this->call_('get', $this->url($this->a, '/app/staff'))->assertOk()->assertSee('owner@alpha.example')->assertDontSee('owner@beta.example');
        $this->call_('get', $this->url($this->a, '/app/audit'))->assertOk()->assertDontSee('Beta');
        $this->call_('get', $this->url($this->a, '/app/search?q=owner'))->assertOk()->assertJsonFragment(['hint' => 'owner@alpha.example'])->assertDontSee('beta');
    }

    public function test_a_session_from_one_tenant_does_not_work_on_another(): void
    {
        $this->signIn($this->a, $this->owner($this->a));
        $this->call_('get', $this->url($this->a))->assertOk();
        $this->call_('get', $this->url($this->b))->assertRedirect($this->url($this->b, '/app/login'));
        $this->call_('get', $this->adminUrl())->assertRedirect($this->adminUrl('/login'));
    }

    /** Even if a user id in the session belonged to the other tenant, the stamp refuses it. */
    public function test_the_session_stamp_is_checked(): void
    {
        $this->signIn($this->a, $this->owner($this->a));
        $guard = Auth::guard('web')->getName();
        $this->withSession([$guard => $this->owner($this->b)->id, 'tenant_id' => $this->a->id]);
        $this->call_('get', $this->url($this->b))->assertRedirect($this->url($this->b, '/app/login'));
        $this->assertGuest('web');
    }

    public function test_credentials_and_links_work_on_their_own_tenant_only(): void
    {
        $this->post($this->url($this->b, '/app/login'), ['email' => 'owner@alpha.example', 'password' => self::PASSWORD])->assertSessionHasErrors('email');

        $token = app(AccountTokens::class)->issue($this->owner($this->a), AccountTokens::RESET);
        $this->get($this->url($this->b, "/app/set-password/{$token}"))->assertOk()->assertSee('This link no longer works');
        $this->get($this->adminUrl("/set-password/{$token}"))->assertOk()->assertSee('This link no longer works');
        $this->get($this->url($this->a, "/app/set-password/{$token}"))->assertOk()->assertSee('owner@alpha.example');
    }

    public function test_the_same_email_can_exist_in_two_tenants(): void
    {
        foreach ([$this->a, $this->b] as $tenant) {
            $this->in($tenant, fn () => User::create(['name' => 'Same', 'email' => 'same@example.com']));
        }
        $this->expectException(QueryException::class);
        $this->in($this->a, fn () => User::create(['name' => 'Same', 'email' => 'same@example.com']));
    }

    public function test_jobs_run_as_the_tenant_that_queued_them_and_leave_no_context(): void
    {
        config(['queue.default' => 'database']);
        // Block bodies matter: an arrow function would return the pending dispatch and queue it after the context has ended.
        $this->in($this->a, function () {
            RecordTenantJob::dispatch();
        });
        $this->in($this->b, function () {
            RecordTenantJob::dispatch();
        });
        $this->in($this->a, function () {
            RecordTenantJob::dispatch(fail: true);
        });
        RecordTenantJob::dispatch();
        RecordTenantJob::$seen = [];

        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 2048]); // This process has run many tests and is large; the worker must not stop for that.

        $this->assertSame([$this->a->id, $this->b->id, $this->a->id, null], RecordTenantJob::$seen);
        $this->assertNull($this->context()->id());
    }

    public function test_a_job_run_inline_restores_the_callers_context(): void
    {
        $this->in($this->a, function () {
            RecordTenantJob::dispatchSync();
            $this->assertSame($this->a->id, $this->context()->id());
        });
    }

    public function test_context_is_restored_after_an_exception(): void
    {
        try {
            $this->in($this->a, fn () => throw new \RuntimeException);
        } catch (\RuntimeException) {
        }
        $this->assertNull($this->context()->id());
        $this->assertFalse($this->context()->isPlatform());
    }

    public function test_cache_keys_do_not_collide(): void
    {
        $cache = app(TenantCache::class);
        $this->in($this->a, fn () => $cache->put('total', 'A', 60));
        $this->in($this->b, fn () => $cache->put('total', 'B', 60));

        $this->assertSame('A', $this->in($this->a, fn () => $cache->get('total')));
        $this->assertNull(Cache::get('total'));
        $this->expectException(MissingTenantContext::class);
        $cache->get('total');
    }

    public function test_files_are_confined_to_the_tenant(): void
    {
        Storage::fake('local');
        $storage = app(TenantStorage::class);
        $file = $this->in($this->a, fn () => $storage->store(UploadedFile::fake()->image('../../evil.png'), 'logo'));

        $this->assertMatchesRegularExpression("#^tenants/{$this->a->ulid}/logo/[0-9a-z]+\\.(png|jpg)$#i", $file->path);
        $this->assertNull($this->in($this->b, fn () => StoredFile::query()->find($file->id)));

        $refused = 0;
        foreach ([[$this->b, $file->path], [$this->a, "tenants/{$this->a->ulid}/../{$this->b->ulid}/x"], [$this->a, '/etc/passwd']] as [$tenant, $path]) {
            try {
                $this->in($tenant, fn () => $storage->response((new StoredFile)->forceFill(['path' => $path, 'mime_type' => 'image/png'])));
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }
        $this->assertSame(3, $refused);
    }

    public function test_the_logo_url_serves_each_companys_own_file(): void
    {
        Storage::fake('local');
        $this->signIn($this->a, $this->owner($this->a));
        $this->call_('put', $this->url($this->a, '/app/settings/branding'), ['logo' => UploadedFile::fake()->image('a.png', 20, 20)])->assertSessionHasNoErrors();
        $this->get($this->url($this->a, '/brand/logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($this->url($this->b, '/brand/logo'))->assertNotFound();
    }

    public function test_unknown_hosts_are_not_found(): void
    {
        $this->get('http://nobody.courier.test/app')->assertNotFound();
        $this->get('http://evil.example/app/login')->assertNotFound();
        $this->get('http://courier.test/app')->assertNotFound();
        $this->a->domains()->create(['host' => 'unverified.example', 'type' => 'custom']);
        $this->get('http://unverified.example/app/login')->assertNotFound();
    }

    public function test_audit_entries_are_append_only_and_tenant_scoped(): void
    {
        $entry = $this->in($this->a, fn () => app(AuditLogger::class)->record('test.event', 'Something', null, [], ['password' => 'secret-value']));
        $this->assertSame('[hidden]', $entry->new_values['password']);
        $this->assertNull($this->in($this->b, fn () => AuditLog::query()->find($entry->id)));

        foreach ([fn () => $entry->update(['description' => 'x']), fn () => $entry->delete()] as $attempt) {
            try {
                $this->in($this->a, $attempt);
                $this->fail('An audit entry was changed.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('cannot be', $e->getMessage());
            }
        }
    }
}

class RecordTenantJob implements ShouldQueue
{
    use Queueable;

    /** @var list<int|null> */
    public static array $seen = [];

    public function __construct(private readonly bool $fail = false) {}

    public function handle(TenantContext $context): void
    {
        self::$seen[] = $context->id();

        if ($this->fail) {
            throw new \RuntimeException('Failing on purpose.');
        }
    }
}
