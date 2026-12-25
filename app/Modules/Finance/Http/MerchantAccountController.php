<?php

namespace App\Modules\Finance\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Money\Money;
use App\Core\Support\Period;
use App\Modules\Finance\Credit;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Places;
use App\Modules\Finance\Statement;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\PriceBook;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The account of one merchant: balances, statement, terms, payments. */
class MerchantAccountController
{
    public function __construct(private readonly Statement $statement, private readonly Ledger $ledger, private readonly Places $places, private readonly TenantContext $context) {}

    public function show(Request $request, Merchant $merchant, Credit $credit): View
    {
        self::authorizeSight($request, $merchant);
        [$currency, $period] = self::selection($request, $merchant, $this->statement);

        return view('tenant.merchants.account', [
            'merchant' => $merchant, 'currency' => $currency, 'currencies' => $this->statement->currencies($merchant), 'period' => $period, 'statement' => $this->statement->of($merchant, $currency, $period), 'balances' => self::balances($this->ledger, $merchant, $currency),
            'credit' => $credit->position($merchant), 'payments' => Payment::query()->with('branch', 'bankAccount')->where('merchant_id', $merchant->id)->latest('id')->limit(20)->get(), 'accounts' => $merchant->bankAccounts()->get(),
            'sources' => $this->places->options($request->user()), 'operation' => (string) Str::uuid(), 'today' => $this->ledger->today(), 'all' => (new PriceBook($this->context))->currencies(),
        ]);
    }

    public function terms(Request $request, Merchant $merchant, AuditLogger $audit): RedirectResponse
    {
        self::authorizeSight($request, $merchant);
        $data = $request->validate([
            'currency' => ['nullable', Rule::in((new PriceBook($this->context))->currencies())], 'credit_limit' => ['nullable', 'decimal:0,4', 'min:0', 'max:999999999999'], 'billing_cycle' => ['required', Rule::in(array_keys(Merchant::BILLING_CYCLES))],
            'payment_days' => ['nullable', 'integer', 'min:0', 'max:365'], 'settlement_cycle' => ['required', Rule::in(array_keys(Merchant::SETTLEMENT_CYCLES))],
        ]);
        DB::transaction(function () use ($merchant, $data, $audit) {
            $locked = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $locked->fill($data);
            $locked->save();
            $audit->recordChanges('merchant.terms', "Changed the terms of {$locked->business_name}", $locked);
        });

        return back()->with('status', __('Terms saved.'));
    }

    public function pay(Request $request, Merchant $merchant, Payments $payments): RedirectResponse
    {
        self::authorizeSight($request, $merchant);
        $data = $request->validate(['into' => ['required', 'string'], 'currency' => ['required', 'string', 'size:3'], 'amount' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'reference' => ['nullable', 'string', 'max:80'], 'received_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:300'], 'operation_id' => ['required', 'uuid']]);
        $payments->record($request->user(), $merchant, Money::of($data['amount'], $data['currency']), $this->places->find($request->user(), $data['into']), $data, $data['operation_id']);

        return back()->with('status', __('Payment recorded.'));
    }

    public function reverse(Request $request, Merchant $merchant, Payment $payment, Payments $payments): RedirectResponse
    {
        self::authorizeSight($request, $merchant);
        abort_unless($payment->merchant_id === $merchant->id, 404);
        $payments->reverse($request->user(), $payment, $request->validate(['reason' => ['required', 'string', 'max:200']])['reason']);

        return back()->with('status', __('Payment reversed.'));
    }

    public function refund(Request $request, Merchant $merchant, Payouts $payouts): RedirectResponse
    {
        self::authorizeSight($request, $merchant);
        $data = $request->validate(['from' => ['required', 'string'], 'currency' => ['required', 'string', 'size:3'], 'amount' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'reference' => ['nullable', 'string', 'max:80'], 'operation_id' => ['required', 'uuid']]);
        $payouts->refund($request->user(), $merchant, Money::of($data['amount'], $data['currency']), $this->places->find($request->user(), $data['from']), $data['reference'] ?? null, $data['operation_id']);

        return back()->with('status', __('Paid out.'));
    }

    public function invoice(Request $request, Merchant $merchant, Invoicing $invoicing): RedirectResponse
    {
        self::authorizeSight($request, $merchant);
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'], 'operation_id' => ['required', 'uuid']]);
        $invoice = $invoicing->issue($merchant, $data['currency'], $request->user(), ['operation_id' => $data['operation_id']]);

        return $invoice ? redirect()->route('tenant.invoices.show', $invoice)->with('status', __('Invoice issued.')) : back()->with('error', __('There are no charges to invoice.'));
    }

    /** @return array<string, Money> what the merchant has with the company, by account, and what receivers still have to pay */
    public static function balances(Ledger $ledger, Merchant $merchant, string $currency): array
    {
        return ['expected' => Money::of((string) CashCollection::expected()->where('merchant_id', $merchant->id)->where('currency', $currency)->sum('cod_amount'), $currency)]
            + array_map(fn (string $purpose) => $ledger->balance($purpose, $currency, $merchant->id), ['cod' => 'cod_payable', 'settled' => 'settlements_payable', 'credit' => 'merchant_credit', 'reserved' => 'reserved', 'uninvoiced' => 'uninvoiced', 'owed' => 'receivables']);
    }

    /** @return array{0: string, 1: Period} */
    public static function selection(Request $request, Merchant $merchant, Statement $statement): array
    {
        $data = $request->validate(['currency' => ['nullable', 'string', 'size:3'], 'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'required_with:from']]);
        $currencies = $statement->currencies($merchant);

        return [in_array($data['currency'] ?? '', $currencies, true) ? $data['currency'] : $currencies[0], isset($data['from'], $data['to']) ? Period::between($data['from'], $data['to']) : Period::lastDays(30)];
    }

    public static function authorizeSight(Request $request, Merchant $merchant): void
    {
        abort_unless(Merchant::query()->visibleTo($request->user())->whereKey($merchant->id)->exists(), 404);
    }
}
