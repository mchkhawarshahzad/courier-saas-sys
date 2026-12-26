<?php

namespace App\Modules\Reports\Http;

use App\Core\Support\Period;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Reports\BuildReportExport;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\ReportCatalogue;
use App\Modules\Reports\ReportFilters;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController
{
    public function index(Request $request): View
    {
        return view('tenant.reports.index', [
            'reports' => ReportCatalogue::for($request->user()),
            'exports' => ReportCatalogue::mayExport($request->user()) ? ReportExport::query()->with('file')->where('user_id', $request->user()->id)->latest('id')->limit(20)->get() : null,
        ]);
    }

    public function show(Request $request, string $report): View
    {
        $definition = ReportCatalogue::find($report, $request->user()) ?? abort(404);
        $filters = ReportFilters::make($request->user(), $this->values($request));
        $page = max(1, (int) $request->query('page', '1'));
        $total = $definition->count($filters);

        return view('tenant.reports.show', [
            'report' => $definition, 'mayExport' => ReportCatalogue::mayExport($request->user()), 'filters' => $filters, 'summary' => $definition->summary($filters),
            'rows' => (new LengthAwarePaginator($definition->page($filters, $page, 50), $total, 50, $page, ['path' => $request->url()]))->withQueryString(),
            'branches' => $request->user()->type === UserType::Merchant ? collect() : Branch::query()->visibleTo($request->user())->orderBy('name')->get(),
            'services' => ServiceType::query()->orderBy('name')->get(),
            'riders' => $definition->perRider() && $request->user()->type !== UserType::Merchant ? Rider::query()->visibleTo($request->user())->with('user')->get()->sortBy('user.name')->mapWithKeys(fn (Rider $r) => [$r->ulid => $r->user->name]) : null,
            'merchants' => Merchant::query()->visibleTo($request->user())->orderBy('business_name')->limit(1000)->get(),
        ]);
    }

    public function export(Request $request, string $report): RedirectResponse
    {
        ReportCatalogue::find($report, $request->user()) ?? abort(404);
        $format = $request->validate(['format' => ['required', Rule::in(array_keys(ReportExport::FORMATS))]])['format'];
        $filters = ReportFilters::make($request->user(), $this->values($request));

        DB::transaction(function () use ($request, $report, $format, $filters) {
            $export = ReportExport::create(['user_id' => $request->user()->id, 'report' => $report, 'format' => $format, 'filters' => $filters->toArray(), 'status' => 'queued']);
            BuildReportExport::dispatch($export->id)->afterCommit();
        });

        return redirect()->to(app(AuthArea::class)->route('reports.index'))->with('status', __('Your file is being made. It appears here when it is ready.'));
    }

    public function download(ReportExport $export, TenantStorage $storage): StreamedResponse
    {
        abort_unless($export->file !== null, 404);

        return $storage->download($export->file);
    }

    /** @return array<string, string> */
    private function values(Request $request): array
    {
        $values = array_filter($request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'], 'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'branch' => ['nullable', 'string', 'max:26'], 'service' => ['nullable', 'string', 'max:26'], 'merchant' => ['nullable', 'string', 'max:26'], 'rider' => ['nullable', 'string', 'max:26'],
        ]));

        if (isset($values['from'], $values['to']) && Period::between($values['from'], $values['to'])->days() > ReportFilters::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('Choose a period of up to one year.')]);
        }

        return $values;
    }
}
