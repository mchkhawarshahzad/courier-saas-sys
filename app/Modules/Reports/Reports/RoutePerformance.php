<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Dispatch\Geo;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RoutePerformance extends Report
{
    public function key(): string
    {
        return 'routes';
    }

    public function title(): string
    {
        return 'Route performance';
    }

    public function text(): string
    {
        return 'Every run finished in the period: stops, time and the distance between the places where results were saved.';
    }

    public function perRider(): bool
    {
        return true;
    }

    public function columns(): array
    {
        return [
            'run' => ['Run'], 'day' => ['Date', 'date'], 'rider' => ['Rider'], 'branch_name' => ['Branch'], 'stops' => ['Stops', 'number'], 'done' => ['Done', 'number'], 'failed' => ['Not done', 'number'],
            'success' => ['Success'], 'hours' => ['Hours', 'number'], 'per_stop' => ['Minutes per stop', 'number'], 'km' => ['Distance (km)', 'number'],
        ];
    }

    public function rows(ReportFilters $filters): iterable
    {
        foreach ($this->query($filters)->lazyByIdDesc(200) as $run) {
            yield $this->row($run);
        }
    }

    public function count(ReportFilters $filters): int
    {
        return $this->query($filters)->count();
    }

    public function page(ReportFilters $filters, int $page, int $size): array
    {
        return array_values($this->query($filters)->orderByDesc('id')->forPage($page, $size)->get()->map(fn (Run $r) => $this->row($r))->all());
    }

    public function summary(ReportFilters $filters): array
    {
        $runs = $this->count($filters);
        $minutes = (float) $this->query($filters)->toBase()->sum(DB::raw('TIMESTAMPDIFF(MINUTE, started_at, finished_at)'));
        $stops = DB::table('run_stops')->whereIn('run_id', $this->query($filters)->toBase()->select('runs.id'))->whereIn('status', ['done', 'failed'])->selectRaw("COUNT(*) AS n, COALESCE(SUM(status = 'done'), 0) AS done")->first();

        return [
            'Runs' => $runs, 'Stops' => (int) $stops->n, 'Success' => ShipmentReport::percent((int) $stops->done, (int) $stops->n),
            'Stops per run' => $runs ? number_format($stops->n / $runs, 1) : '–', 'Minutes per stop' => $stops->n > 0 ? number_format($minutes / $stops->n, 1) : '–',
        ];
    }

    /** @return Builder<Run> */
    private function query(ReportFilters $filters)
    {
        return $filters->during(Run::query(), 'runs.finished_at')->whereNotNull('runs.started_at')->whereIn('runs.rider_id', $filters->riders()->select('riders.id'))->with(['rider.user', 'branch', 'stops.attempts']);
    }

    /** @return array<string, mixed> */
    private function row(Run $run): array
    {
        $closed = $run->stops->whereIn('status', ['done', 'failed']);
        $done = $closed->where('status', 'done')->count();
        $minutes = (int) $run->started_at->diffInMinutes($run->finished_at);
        $places = $closed->flatMap->attempts->sortBy('occurred_at')->filter(fn ($a) => $a->latitude !== null)->map(fn ($a) => [(float) $a->latitude, (float) $a->longitude])->values();
        $km = null;

        foreach ($places->skip(1) as $i => $place) {
            $km = ($km ?? 0) + Geo::km($places[$i - 1], $place);
        }

        return [
            '_rider' => $run->rider->ulid, 'run' => $run->number, 'day' => $run->date->format('j M Y'), 'rider' => $run->rider->user->name, 'branch_name' => $run->branch->name,
            'stops' => $closed->count(), 'done' => $done, 'failed' => $closed->count() - $done, 'success' => ShipmentReport::percent($done, $closed->count()),
            'hours' => number_format($minutes / 60, 1), 'per_stop' => $closed->isEmpty() ? null : number_format($minutes / $closed->count(), 1), 'km' => $km === null ? null : number_format($km, 1),
        ];
    }
}
