<?php

namespace Tests\Feature;

use App\Modules\Operations\Issues;
use App\Modules\Operations\Jobs\BackUpNow;
use App\Modules\Operations\Models\SystemIssue;
use App\Modules\Operations\Notifications\SystemAlert;
use App\Modules\Operations\RouteTimes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platformReady();
    }

    public function test_faults_are_one_line_each_and_hold_nothing_personal(): void
    {
        Route::get('/broken/{who}', function (string $who) {
            throw new RuntimeException("Cannot reach '{$who}' at zoya@post.example, +92 301 7654321 with key-abcdefghijklmnopqrstuvwxyz0 at https://x.example/?key=1");
        })->name('broken');
        Route::get('/sql/{who}', fn (string $who) => DB::table('nowhere')->where('name', $who)->get());
        foreach (['Zoya', 'Omid'] as $who) {
            $this->get("http://admin.courier.test/broken/{$who}?password=hunter2")->assertStatus(500);
        }
        $this->get('http://admin.courier.test/sql/Zoya')->assertStatus(500);

        $this->assertSame([2, 1], SystemIssue::query()->orderBy('id')->pluck('times')->all());
        $all = SystemIssue::query()->get()->toJson();
        foreach (['Zoya', 'Omid', 'post.example', '7654321', 'key-abc', 'hunter2', 'x.example'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringContainsString('Cannot reach', $all);
        $this->assertStringContainsString('SQLSTATE', $all);
        $this->assertStringContainsString('GET broken', $all);
    }

    public function test_admins_hear_of_a_new_fault_once_and_again_when_it_comes_back(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $fault = function () {
            app(Issues::class)->error(new RuntimeException('It broke'));
        };
        $fault();
        $this->artisan('system:watch')->assertSuccessful();
        $fault();
        $this->travel(5)->minutes();
        $this->artisan('system:watch');
        Notification::assertSentToTimes($admin, SystemAlert::class, 1);

        $this->signInAdmin($admin);
        $this->call_('get', $this->adminUrl('/system/faults'))->assertOk()->assertSee('It broke');
        $issue = SystemIssue::query()->sole();
        $this->call_('put', $this->adminUrl("/system/faults/{$issue->id}"))->assertSessionHasNoErrors();
        $this->call_('get', $this->adminUrl('/system/faults'))->assertDontSee('It broke');
        $this->travel(5)->minutes();
        $fault();
        $this->artisan('system:watch');
        Notification::assertSentToTimes($admin, SystemAlert::class, 2);
        $this->assertNull($issue->fresh()->solved_at);
    }

    public function test_slow_queries_are_grouped_without_their_values(): void
    {
        config(['monitoring.slow_query_background' => 100]);
        foreach (["select * from `users` where `email` = 'zoya@post.example' and `id` in (?, ?, ?)", "select * from `users` where `email` = 'omid@post.example' and `id` in (?, ?)"] as $i => $sql) {
            app(Issues::class)->query(new QueryExecuted($sql, [], 150.0 + $i * 100, DB::connection()));
        }
        app(Issues::class)->query(new QueryExecuted('select 1', [], 5.0, DB::connection()));
        $issue = SystemIssue::query()->sole();
        $this->assertSame([2, 250, 'select * from `users` where `email` = ? and `id` in (?…)'], [$issue->times, $issue->worst_ms, $issue->title]);
    }

    public function test_times_of_pages_are_counted_and_stored_once(): void
    {
        Redis::connection('cache')->del('route-times', 'route-times:taken');
        config(['monitoring.times' => true]);
        $this->signInAdmin($admin = $this->admin());
        $this->call_('get', $this->adminUrl('/system'))->assertOk()->assertSee('Backups');
        $times = app(RouteTimes::class);
        foreach (range(1, 94) as $i) {
            $times->add('x.fast', 20, false);
        }
        foreach (range(1, 6) as $i) {
            $times->add('x.fast', 700, $i === 1);
        }
        $times->add('x.slow', 9000, false);
        $this->artisan('system:watch');
        $this->artisan('system:watch');
        $report = collect($times->report(24))->keyBy('route');
        $this->assertSame(['route' => 'x.fast', 'requests' => 100, 'failures' => 1, 'average' => 60, 'p95' => 800], $report['x.fast']);
        $this->assertNull($report['x.slow']['p95']);
        $this->assertSame(1, $report['platform.system']['requests']);
        $times->add('x.fast', 20, false);
        $times->store();
        $this->assertSame(101, collect($times->report(24))->firstWhere('route', 'x.fast')['requests']);
        $this->call_('get', $this->adminUrl('/system/speed'))->assertOk()->assertSee('More than 3 s');
    }

    public function test_failed_jobs_can_be_tried_again_or_dropped(): void
    {
        $add = fn (string $id) => DB::table('failed_jobs')->insert(['uuid' => $id, 'connection' => 'sync', 'queue' => 'default', 'payload' => json_encode(['uuid' => $id, 'displayName' => 'App\\Jobs\\SendThing', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 3, 'data' => []]), 'exception' => "RuntimeException: No answer for 'Zoya' in /app/x.php:3\nStack", 'failed_at' => now()]);
        $add('a-1');
        $add('a-2');
        $this->signInAdmin($this->admin());
        $this->call_('get', $this->adminUrl('/system/jobs'))->assertOk()->assertSee('SendThing')->assertSee('No answer for')->assertDontSee('Zoya');
        $this->call_('post', $this->adminUrl('/system/jobs/a-1'), ['action' => 'forget'])->assertSessionHas('status');
        $this->assertSame(['a-2'], DB::table('failed_jobs')->pluck('uuid')->all());
        $this->call_('post', $this->adminUrl('/system/jobs/nope'), ['action' => 'forget'])->assertNotFound();
        Queue::fake();
        $this->call_('post', $this->adminUrl('/system/backup'))->assertSessionHas('status');
        Queue::assertPushed(BackUpNow::class);
    }

    public function test_only_platform_admins_see_it(): void
    {
        $t = $this->tenant();
        $this->signIn($t, $this->owner($t));
        $this->call_('get', $this->adminUrl('/system'))->assertRedirect();
    }
}
