<?php

namespace App\Modules\Onboarding\Http;

use App\Modules\Branches\BranchAccess;
use App\Modules\Onboarding\ContactImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Merchants and customers from a file. Also a step of the first setup. */
class ContactImportController
{
    public function __construct(private readonly BranchAccess $access) {}

    public function create(Request $request): View
    {
        $this->authorize($request);

        return view('tenant.merchants.import', ['columns' => ContactImport::COLUMNS]);
    }

    public function store(Request $request, ContactImport $import): RedirectResponse
    {
        $this->authorize($request);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(ContactImport::COLUMNS))], 'file' => ['required', 'file', 'max:5120', 'extensions:csv,txt,xlsx']], ['file.extensions' => __('Upload a CSV or Excel (.xlsx) file.')]);
        $result = $import->run($request->user(), $data['kind'], $request->file('file'));

        if ($result['problems'] !== []) {
            return back()->withInput()->with('problems', $result['problems']);
        }

        return back()->with('status', trans_choice(':count added.|:count added.', $result['added']).($result['known'] ? ' '.__(':count were here already.', ['count' => $result['known']]) : ''));
    }

    public function template(string $kind): StreamedResponse
    {
        return response()->streamDownload(function () use ($kind) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_keys(ContactImport::COLUMNS[$kind]), escape: '');
            fclose($out);
        }, "{$kind}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Staff of one branch cannot add merchants for the whole company. */
    private function authorize(Request $request): void
    {
        abort_unless($this->access->ids($request->user()) === null, 403);
    }
}
