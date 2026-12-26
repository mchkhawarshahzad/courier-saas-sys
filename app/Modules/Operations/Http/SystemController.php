<?php

namespace App\Modules\Operations\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Health\HealthController;
use App\Modules\Operations\Issues;
use App\Modules\Operations\Jobs\BackUpNow;
use App\Modules\Operations\Models\Backup;
use App\Modules\Operations\Models\SystemIssue;
use App\Modules\Operations\RouteTimes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

/** The state of the platform itself: what runs, what failed, what is slow, and whether it could be restored. */
class SystemController
{
    public function show(HealthController $health): View
    {
        return view('platform.system.show', [
            'checks' => $health->checks(), 'trouble' => Backup::trouble(), 'backups' => Backup::query()->latest('id')->limit(10)->get(), 'keeps' => config('backup'),
            'local' => config('filesystems.disks.'.config('backup.disk').'.driver') === 'local',
            'faults' => SystemIssue::query()->where('kind', 'error')->whereNull('solved_at')->count(), 'failed' => DB::table('failed_jobs')->count(),
        ]);
    }

    public function faults(Request $request): View
    {
        $solved = $request->boolean('solved');

        return view('platform.system.faults', [
            'solved' => $solved, 'issues' => SystemIssue::query()->where('kind', 'error')->when($solved, fn ($q) => $q->whereNotNull('solved_at'), fn ($q) => $q->whereNull('solved_at'))->orderByDesc('last_at')->paginate(25)->withQueryString(),
        ]);
    }

    public function solve(SystemIssue $issue): RedirectResponse
    {
        $issue->update(['solved_at' => now()]);

        return back()->with('status', 'Marked as solved. It comes back here if it happens again.');
    }

    public function speed(Request $request, RouteTimes $times): View
    {
        $hours = (int) ($request->validate(['hours' => ['nullable', 'in:24,168,720']])['hours'] ?? 24);

        return view('platform.system.speed', ['hours' => $hours, 'measured' => (bool) config('monitoring.times'), 'pages' => $times->report($hours), 'queries' => SystemIssue::query()->where('kind', 'query')->where('last_at', '>', now()->subHours($hours))->orderByDesc('worst_ms')->limit(25)->get()]);
    }

    public function jobs(): View
    {
        $jobs = DB::table('failed_jobs')->orderByDesc('id')->paginate(25);
        $rows = array_map(fn ($job) => [
            'uuid' => $job->uuid, 'queue' => $job->queue, 'at' => $job->failed_at, 'name' => class_basename((string) (json_decode($job->payload, true)['displayName'] ?? 'Unknown')),
            // The first line holds the class and its message; the message may name a person.
            'reason' => class_basename(strtok($job->exception, ":\n") ?: '').': '.Issues::words(new RuntimeException((string) preg_replace('/^[^:]*:\s*/', '', strtok($job->exception, "\n") ?: ''))),
        ], $jobs->items());

        return view('platform.system.jobs', ['jobs' => $jobs, 'rows' => $rows]);
    }

    public function job(Request $request, string $job, AuditLogger $audit): RedirectResponse
    {
        $retry = $request->validate(['action' => ['required', 'in:retry,forget']])['action'] === 'retry';
        abort_unless($job === 'all' || DB::table('failed_jobs')->where('uuid', $job)->exists(), 404);

        if (! $retry && $job === 'all') {
            abort(422);
        }

        $retry ? Artisan::call('queue:retry', ['id' => [$job]]) : DB::table('failed_jobs')->where('uuid', $job)->delete();
        $audit->record($retry ? 'system.jobs_retried' : 'system.job_dropped', $retry ? 'Tried failed jobs again' : 'Dropped a failed job', null, [], ['job' => $job]);

        return back()->with('status', $retry ? 'It is tried again.' : 'The job is dropped.');
    }

    public function backup(AuditLogger $audit): RedirectResponse
    {
        BackUpNow::dispatch();
        $audit->record('system.backup_ordered', 'Started a backup');

        return back()->with('status', 'The backup has started. This page shows it when it is done.');
    }
}
