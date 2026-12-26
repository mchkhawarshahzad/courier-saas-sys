<?php

namespace App\Modules\Reports;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Reports\Models\ReportExport;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BuildReportExport implements ShouldQueue
{
    use Queueable;

    public const KEEP_DAYS = 7;

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(private readonly int $exportId)
    {
        // Its own connection: a long report must not be handed to a second worker while the first is still writing it.
        $this->onConnection(config('queue.default') === 'redis' ? 'redis-long' : config('queue.default'))->onQueue('reports');
    }

    public function handle(TenantStorage $storage, ReportWriter $writer): void
    {
        $export = ReportExport::query()->with('user')->find($this->exportId);

        if ($export === null || $export->stored_file_id !== null) {
            return;
        }

        app()->setLocale($export->user->preferredLocale() ?? config('app.locale'));
        $report = ReportCatalogue::find($export->report, $export->user);
        $path = (string) tempnam(sys_get_temp_dir(), 'report');

        try {
            // Access is read now, not when the button was pressed.
            if ($report === null || ! $export->user->is_active || ! ReportCatalogue::mayExport($export->user)) {
                throw new DomainRuleViolation(__('You no longer have access to exports.'));
            }

            $filters = ReportFilters::make($export->user, $export->filters);
            $rows = $writer->write($report, $filters, $export->format, $path);
            $name = $report->key().'-'.($report->usesPeriod() ? implode('-to-', [$export->filters['from'], $export->filters['to']]) : now()->toDateString()).'.'.$export->format;
            $file = $storage->storeGenerated($path, $export->format, 'reports', $name, ReportWriter::MIME[$export->format]);
            $export->update(['status' => 'ready', 'row_count' => $rows, 'stored_file_id' => $file->id, 'expires_at' => now()->addDays(self::KEEP_DAYS)]);
        } catch (DomainRuleViolation $e) {
            $export->update(['status' => 'failed', 'failure' => $e->getMessage()]);
        } finally {
            @unlink($path);
        }
    }

    public function failed(): void
    {
        app(TenantContext::class)->runAsPlatform(function () {
            ReportExport::query()->whereKey($this->exportId)->update(['status' => 'failed', 'failure' => __('The report could not be made. Please try again.'), 'updated_at' => now()]);
        });
    }
}
