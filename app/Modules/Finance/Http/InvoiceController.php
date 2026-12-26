<?php

namespace App\Modules\Finance\Http;

use App\Modules\Finance\Document;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Finance\Models\Payment;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Invoices for staff and, over their own, for merchants in the portal. */
class InvoiceController
{
    public const STATES = ['open' => 'To be paid', 'overdue' => 'Overdue', 'paid' => 'Paid'];

    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:40'], 'merchant' => ['nullable', 'string', 'size:26'], 'state' => ['nullable', Rule::in(array_keys(self::STATES))], 'kind' => ['nullable', Rule::in(array_keys(Invoice::KINDS))]]);
        $user = $request->user();
        $portal = $user->type === UserType::Merchant;
        $today = now($this->context->tenantOrFail()->timezone)->toDateString();
        $invoices = Invoice::query()->visibleTo($user)->with('merchant')->when($filters['q'] ?? null, fn ($q, $v) => $q->where('number', $v))->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when(! $portal && ($filters['merchant'] ?? null), fn ($q) => $q->whereHas('merchant', fn ($q) => $q->where('ulid', $filters['merchant'])))
            ->when($filters['state'] ?? null, fn ($q, $v) => match ($v) {
                'paid' => $q->whereColumn('settled', '>=', 'total')->where('kind', '!=', 'credit_note'), 'overdue' => $q->open()->where('due_on', '<', $today), default => $q->open(),
            });

        return view($portal ? 'portal.invoices' : 'tenant.invoices.index', [
            'filters' => array_filter($filters), 'invoices' => $invoices->latest('id')->paginate(25)->withQueryString(),
            ...($portal ? [] : [
                'merchants' => Merchant::query()->visibleTo($user)->orderBy('business_name')->get(['id', 'ulid', 'business_name']),
                'open' => MerchantCharge::query()->open()->whereIn('merchant_id', Merchant::query()->visibleTo($user)->select('id'))->with('merchant')->groupBy('merchant_id', 'currency')->selectRaw('merchant_id, currency, SUM(amount) as amount, COUNT(*) as n, MIN(charged_on) as charged_on')->get(),
            ]),
        ]);
    }

    public function show(Request $request, Invoice $invoice): View
    {
        $this->authorizeSight($request, $invoice);

        return view($request->user()->type === UserType::Merchant ? 'portal.invoice' : 'tenant.invoices.show', [
            'i' => $invoice->load('merchant', 'relatesTo', 'notes', 'issuer', 'allocations.payment', 'allocations.creditNote', 'items.shipment', 'items.charge'), 'operation' => (string) Str::uuid(),
        ]);
    }

    public function note(Request $request, Invoice $invoice, Invoicing $invoicing): RedirectResponse
    {
        $this->authorizeSight($request, $invoice);
        $data = $request->validate(['kind' => ['required', Rule::in(['credit_note', 'debit_note'])], 'amount' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'reason' => ['required', 'string', 'max:300'], 'operation_id' => ['required', 'uuid']]);
        $note = $invoicing->note($request->user(), $invoice, $data['kind'], $data['amount'], $data['reason'], $data['operation_id']);

        return redirect()->route('tenant.invoices.show', $note)->with('status', __('Issued.'));
    }

    public function pdf(Request $request, Invoice $invoice, Document $document): Response
    {
        $this->authorizeSight($request, $invoice);

        return $document->pdf('tenant.invoices.pdf', $invoice->number, ['i' => $invoice->load('merchant', 'relatesTo', 'items.shipment', 'items.charge')]);
    }

    public function receipt(Request $request, Payment $payment, Document $document): Response
    {
        abort_unless(Payment::query()->visibleTo($request->user())->whereKey($payment->id)->exists(), 404);

        return $document->pdf('tenant.invoices.receipt', $payment->number, ['p' => $payment->load('merchant', 'allocations.invoice', 'branch', 'bankAccount')]);
    }

    private function authorizeSight(Request $request, Invoice $invoice): void
    {
        abort_unless(Invoice::query()->visibleTo($request->user())->whereKey($invoice->id)->exists(), 404);
    }
}
