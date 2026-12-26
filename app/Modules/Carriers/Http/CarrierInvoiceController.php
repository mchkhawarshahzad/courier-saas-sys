<?php

namespace App\Modules\Carriers\Http;

use App\Modules\Carriers\CarrierInvoices;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierInvoice;
use App\Modules\Finance\Ledger;
use App\Modules\Pricing\PriceBook;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CarrierInvoiceController
{
    public function __construct(private readonly CarrierInvoices $invoices) {}

    public function index(PriceBook $book, Ledger $ledger): View
    {
        return view('tenant.carriers.invoices', [
            'rows' => CarrierInvoice::query()->with('account')->withCount(['lines', 'lines as undecided' => fn ($q) => $q->whereNull('decision')])->withSum('lines as charged', 'charged')->orderByDesc('id')->paginate(30),
            'accounts' => CarrierAccount::query()->orderBy('name')->pluck('name', 'ulid'), 'currencies' => $book->currencies(), 'today' => $ledger->today(),
        ]);
    }

    public function store(Request $request, PriceBook $book): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['required', 'string', 'size:26'], 'number' => ['required', 'string', 'max:60'], 'currency' => ['required', Rule::in($book->currencies())], 'invoiced_on' => ['required', 'date_format:Y-m-d'], 'tax' => ['nullable', 'decimal:0,4', 'gte:0', 'lt:1000000000'],
            'file' => ['required', 'file', 'extensions:csv,xlsx', 'mimes:csv,txt,xlsx', 'max:5120'],
        ], [], ['invoiced_on' => __('date')]);
        $invoice = $this->invoices->read($request->user(), CarrierAccount::query()->where('ulid', $data['account'])->firstOrFail(), ['number' => $data['number'], 'currency' => $data['currency'], 'invoiced_on' => $data['invoiced_on'], 'tax' => $data['tax'] ?? null], $request->file('file'));

        return redirect()->route('tenant.carriers.invoices.show', $invoice);
    }

    public function show(Request $request, CarrierInvoice $invoice): View
    {
        $sums = $invoice->lines()->reorder()->groupBy('result')->selectRaw("result, COUNT(*) as n, SUM(charged) as charged, SUM(decision IS NULL) as undecided, SUM(IF(decision = 'accepted', charged, 0)) as accepted")->get()->keyBy('result');

        return view('tenant.carriers.invoice', [
            'i' => $invoice->load('account', 'partner', 'expense', 'statement'), 'sums' => $sums, 'operation' => (string) Str::uuid(),
            // What needs a decision comes first.
            'lines' => $invoice->lines()->reorder()->with('handover.shipment')->orderByRaw('decision IS NOT NULL')->orderByRaw("FIELD(result, 'agreed', 'cheaper')")->orderBy('id')->paginate(100),
        ]);
    }

    public function decide(Request $request, CarrierInvoice $invoice): RedirectResponse
    {
        $data = $request->validate(['lines' => ['required', 'array', 'max:200'], 'lines.*' => ['nullable', Rule::in(['accepted', 'refused'])]]);
        $this->invoices->decide($request->user(), $invoice, array_filter($data['lines']));

        return back()->with('status', __('Saved.'));
    }

    public function post(Request $request, CarrierInvoice $invoice): RedirectResponse
    {
        $this->invoices->post($request->user(), $invoice, $request->validate(['operation_id' => ['required', 'uuid']])['operation_id']);

        return back()->with('status', $invoice->partner_id === null ? __('Accepted. It waits as a bill under Expenses.') : __('Accepted. It goes into the next statement of the partner.'));
    }

    public function discard(Request $request, CarrierInvoice $invoice): RedirectResponse
    {
        $this->invoices->discard($request->user(), $invoice, $request->validate(['reason' => ['required', 'string', 'max:200']])['reason']);

        return back()->with('status', __('Discarded.'));
    }

    public function file(CarrierInvoice $invoice, TenantStorage $storage): StreamedResponse
    {
        return $storage->download($invoice->file ?? abort(404));
    }
}
