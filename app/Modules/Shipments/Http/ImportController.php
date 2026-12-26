<?php

namespace App\Modules\Shipments\Http;

use App\Core\Support\Csv;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Http\AuthArea;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Import\ImportColumns;
use App\Modules\Shipments\Import\ShipmentImporter;
use App\Modules\Shipments\Models\Import;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController
{
    protected const FILE = ['required', 'file', 'max:20480', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx'];

    public function __construct(protected readonly ShipmentImporter $importer, private readonly BranchAccess $access) {}

    public function index(Request $request): View
    {
        return view('tenant.imports.index', [
            'imports' => Import::query()->visibleTo($request->user())->with(['file', 'user', 'origin'])->latest('id')->paginate(15),
            'branches' => $this->access->workplaces($request->user())->mapWithKeys(fn (Branch $b) => [$b->ulid => $b->title()]),
            'merchants' => Merchant::query()->visibleTo($request->user())->where('status', 'active')->orderBy('business_name')->limit(1000)->pluck('business_name', 'ulid'),
            'services' => ServiceType::query()->where('is_active', true)->orderBy('name')->get(),
            'columns' => $this->columns(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => self::FILE,
            'origin_branch' => ['required', Rule::in($this->access->workplaces($request->user())->pluck('ulid')->all())],
            'merchant' => ['nullable', 'string', 'size:26'], 'again' => ['nullable', 'boolean'],
        ], $this->messages());
        $import = $this->importer->upload(
            $request->user(), $request->file('file'), Branch::query()->where('ulid', $data['origin_branch'])->firstOrFail(),
            ($data['merchant'] ?? null) ? Merchant::query()->visibleTo($request->user())->where('status', 'active')->where('ulid', $data['merchant'])->firstOrFail() : null, $request->boolean('again'),
        );

        return redirect()->route('tenant.imports.show', $import);
    }

    public function show(Request $request, Import $import): View
    {
        $show = $request->validate(['rows' => ['nullable', Rule::in(['invalid', 'valid', 'booked'])]])['rows'] ?? ($import->status === 'done' && $import->booked_rows > 0 ? 'booked' : ($import->invalid_rows > 0 ? 'invalid' : 'valid'));
        $counts = $import->rows()->reorder()->toBase()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return view('tenant.imports.show', [
            'import' => $import->load(['file', 'user', 'origin', 'merchant']), 'show' => $show, 'counts' => $counts,
            'rows' => $import->rows()->where('status', $show)->with('shipment')->simplePaginate(50)->withQueryString(),
        ]);
    }

    public function confirm(Import $import): RedirectResponse
    {
        $this->importer->confirm($import);

        return redirect()->to(app(AuthArea::class)->route('imports.show', $import));
    }

    public function discard(Import $import): RedirectResponse
    {
        $this->importer->discard($import);

        return redirect()->to(app(AuthArea::class)->route('imports.index'))->with('status', __('Import discarded. Nothing was booked.'));
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_keys($this->columns()), escape: '');
            fclose($out);
        }, 'shipments.csv', ['Content-Type' => 'text/csv']);
    }

    /** The rows that were not booked, with the reason, ready to correct and upload again. */
    public function errors(Import $import, TenantContext $context): StreamedResponse
    {
        $tenant = $context->tenantOrFail(); // The file is sent after the request has left its context.

        return response()->streamDownload(fn () => $context->run($tenant, function () use ($import) {
            $out = fopen('php://output', 'w');
            $columns = array_keys($this->columns());
            fputcsv($out, ['row', 'problem', ...$columns], escape: '');

            foreach ($import->rows()->reorder()->where('status', 'invalid')->lazyById(1000) as $row) {
                fputcsv($out, array_map(Csv::safe(...), [(string) $row->row_no, implode(' ', $row->errors ?? []), ...array_map(fn ($c) => (string) ($row->payload[$c] ?? ''), $columns)]), escape: '');
            }

            fclose($out);
        }), 'rows-to-correct.csv', ['Content-Type' => 'text/csv']);
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return ['file.mimes' => __('Choose a CSV or Excel (.xlsx) file.'), 'file.extensions' => __('Choose a CSV or Excel (.xlsx) file.')];
    }

    /** @return array<string, array{bool, string}> */
    protected function columns(): array
    {
        return ImportColumns::COLUMNS;
    }
}
