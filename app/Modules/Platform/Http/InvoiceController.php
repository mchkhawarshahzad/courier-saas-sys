<?php

namespace App\Modules\Platform\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Core\Settings\PlatformSettings;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\PlatformInvoice;
use App\Modules\Billing\Models\PlatformPayment;
use App\Modules\Billing\Models\PlatformRefund;
use App\Modules\Billing\Refunds;
use App\Modules\Finance\Document;
use App\Tenancy\Models\Tenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Invoices of the platform to companies. */
class InvoiceController
{
    public const AMOUNT = 'regex:/^\d{1,12}(\.\d{1,4})?$/';

    public function index(Request $request): View
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:open,overdue,paid,refunded,void'], 'currency' => ['nullable', Rule::in(config('platform.currencies'))], 'company' => ['nullable', 'string', 'max:26']]);
        $query = PlatformInvoice::query()->with('tenant')
            ->when($f['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('number', 'like', '%'.addcslashes($term, '%_\\').'%')->orWhereHas('tenant', fn ($q) => $q->where('name', 'like', '%'.addcslashes($term, '%_\\').'%'))->orWhereHas('payments', fn ($q) => $q->where('reference', $term))))
            ->when($f['company'] ?? null, fn ($q, $ulid) => $q->whereHas('tenant', fn ($q) => $q->where('ulid', $ulid)))
            ->when($f['currency'] ?? null, fn ($q, $c) => $q->where('currency', $c))
            ->when($f['status'] ?? null, fn ($q, $s) => match ($s) {
                'overdue' => $q->where('status', 'open')->where('due_at', '<', now()),
                'refunded' => $q->where('refunded', '>', 0),
                default => $q->where('status', $s),
            });

        return view('platform.invoices.index', [
            'filters' => $f, 'invoices' => $query->latest('id')->paginate(30)->withQueryString(),
            'open' => PlatformInvoice::query()->toBase()->where('status', 'open')->groupBy('currency')->orderBy('currency')
                ->selectRaw('currency, SUM(total - paid) as due, COUNT(*) as n, SUM(CASE WHEN due_at < ? THEN total - paid ELSE 0 END) as late', [now()])->get(),
        ]);
    }

    public function show(PlatformInvoice $invoice): View
    {
        return view('platform.invoices.show', ['i' => $invoice->load(['tenant', 'lines', 'payments', 'refunds.lines.line', 'refunds.payment', 'attemptLog']), 'operation' => (string) str()->uuid()]);
    }

    public function pdf(PlatformInvoice $invoice): Response
    {
        return Document::render('billing.pdf', $invoice->number, ['i' => $invoice->load('lines')]);
    }

    /** A line of one's own words, for work outside of plans and add-ons. */
    public function store(Request $request, Tenant $tenant, Invoicing $invoicing, PlatformSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'currency' => ['required', Rule::in(config('platform.currencies'))], 'description' => ['required', 'string', 'max:200'], 'amount' => ['required', self::AMOUNT, 'not_regex:/^0+(\.0+)?$/'],
            'quantity' => ['required', 'integer', 'between:1,100000'], 'income' => ['required', 'in:one_time,recurring,usage'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $price = Money::of($data['amount'], $data['currency']);
        $invoice = $invoicing->issue($tenant, 'typed', $data['currency'], [['kind' => 'typed', 'income' => $data['income'], 'description' => $data['description'], 'quantity' => (int) $data['quantity'], 'unit_price' => $price->amount(), 'amount' => $price->times((int) $data['quantity'])->rounded()]],
            now()->addDays((int) $settings->get('payment_terms_days')), $data['note'] ?? null);

        return to_route('platform.invoices.show', $invoice)->with('status', "Invoice {$invoice->number} is written.");
    }

    public function pay(Request $request, PlatformInvoice $invoice, CompanyBilling $billing): RedirectResponse
    {
        $data = $request->validate(['method' => ['required', 'in:bank,cash,other'], 'reference' => ['required', 'string', 'max:120'], 'amount' => ['required', self::AMOUNT], 'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow']]);
        $billing->record($invoice, $data['method'], $data['reference'], Money::of($data['amount'], $invoice->currency), $data['received_on'] === now()->toDateString() ? null : now()->parse($data['received_on'].' 12:00'));

        return back()->with('status', 'Payment recorded.');
    }

    public function void(Request $request, PlatformInvoice $invoice, Invoicing $invoicing): RedirectResponse
    {
        $invoicing->void($invoice, $request->validate(['reason' => ['required', 'string', 'max:255']])['reason']);

        return back()->with('status', "Invoice {$invoice->number} is withdrawn.");
    }

    public function refund(Request $request, PlatformInvoice $invoice, Refunds $refunds): RedirectResponse
    {
        $data = $request->validate(['payment' => ['required', 'string'], 'lines' => ['required', 'array', 'max:100'], 'lines.*' => ['nullable', self::AMOUNT], 'reason' => ['required', 'string', 'max:255'], 'reference' => ['nullable', 'string', 'max:120'], 'operation_id' => ['required', 'uuid']],
            ['lines.*.regex' => 'Enter an amount such as 49 or 49.50.'], ['lines.*' => 'amount']);
        $payment = PlatformPayment::query()->where('invoice_id', $invoice->id)->where('ulid', $data['payment'])->firstOrFail();
        $refund = $refunds->make($payment, array_filter($data['lines'], filled(...)), $data['reason'], $data['operation_id'], $data['reference'] ?? null);

        return $this->told($refund);
    }

    public function refundAgain(PlatformRefund $refund, Refunds $refunds): RedirectResponse
    {
        return $this->told($refunds->ask($refund));
    }

    private function told(PlatformRefund $refund): RedirectResponse
    {
        if ($refund->state === 'failed') {
            throw new DomainRuleViolation("The refund was refused: {$refund->problem}");
        }

        return back()->with('status', match ($refund->state) {
            'done' => "Refunded {$refund->money()}.",
            'asking' => 'The refund is on its way. The gateway tells us when it is done.',
            default => 'The gateway did not answer. Ask again in a minute; it will not be refunded twice.',
        });
    }
}
