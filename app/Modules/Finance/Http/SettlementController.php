<?php

namespace App\Modules\Finance\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Document;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payout;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Numbers;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Places;
use App\Modules\Finance\Settlements;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SettlementController
{
    public function __construct(private readonly Settlements $settlements, private readonly Payouts $payouts, private readonly Places $places, private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', Rule::in(['ready', 'open', 'done'])]])['view'] ?? 'ready';
        $ready = Settlements::ready()->visibleTo($request->user())->with('merchant')->groupBy('merchant_id', 'currency')->selectRaw('merchant_id, currency, SUM(cod_amount) as cod_amount, COUNT(*) as n, MIN(collected_at) as collected_at');

        return view('tenant.settlements.index', [
            'view' => $view, 'ready' => $ready->get()->sortBy(fn (CashCollection $c) => $c->merchant->business_name), 'operation' => (string) Str::uuid(),
            'settlements' => Settlement::query()->visibleTo($request->user())->with('merchant', 'preparer')->whereIn('status', $view === 'done' ? ['completed', 'void'] : ['prepared', 'approved', 'part_paid'])->orderBy('id', $view === 'done' ? 'desc' : 'asc')->paginate(25)->withQueryString(),
            'open' => Settlement::query()->visibleTo($request->user())->whereIn('status', ['prepared', 'approved', 'part_paid'])->count(),
        ]);
    }

    /** What a settlement for this merchant would contain. */
    public function create(Request $request, Merchant $merchant): View
    {
        MerchantAccountController::authorizeSight($request, $merchant);
        $currency = $request->validate(['currency' => ['required', 'string', 'size:3']])['currency'];
        $collections = Settlements::ready()->with('shipment')->where('merchant_id', $merchant->id)->where('currency', $currency)->orderBy('id')->limit(1000)->get();

        return view('tenant.settlements.create', ['merchant' => $merchant, 'currency' => $currency, 'collections' => $collections, 'operation' => (string) Str::uuid(),
            'charges' => $merchant->charges()->where('currency', $currency)->where('is_prepaid', false)->open()->get(), 'invoices' => $merchant->invoices()->where('currency', $currency)->open()->get()]);
    }

    public function store(Request $request, Merchant $merchant): RedirectResponse
    {
        MerchantAccountController::authorizeSight($request, $merchant);
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'], 'operation_id' => ['required', 'uuid'], 'collections' => ['required', 'array', 'min:1', 'max:1000'], 'collections.*' => ['string', 'size:26'], 'charges' => ['nullable', 'boolean'], 'invoices' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:300'],
            'adjustments' => ['nullable', 'array', 'max:20'], 'adjustments.*.description' => ['nullable', 'required_with:adjustments.*.amount', 'string', 'max:160'], 'adjustments.*.amount' => ['nullable', 'required_with:adjustments.*.description', 'decimal:0,4'],
        ], ['collections.required' => __('Choose at least one collection.')], ['adjustments.*.description' => __('description'), 'adjustments.*.amount' => __('amount')]);
        $settlement = $this->settlements->prepare($request->user(), $merchant, $data['currency'], [
            'collections' => $data['collections'], 'charges' => (bool) ($data['charges'] ?? false), 'invoices' => (bool) ($data['invoices'] ?? false), 'note' => $data['note'] ?? null,
            'adjustments' => array_values(array_filter($data['adjustments'] ?? [], fn ($a) => filled($a['amount'] ?? null))),
        ], $data['operation_id']);

        return redirect()->route('tenant.settlements.show', $settlement)->with('status', __('Prepared. Someone else must approve it.'));
    }

    public function batch(Request $request): RedirectResponse
    {
        $data = $request->validate(['cycle' => ['nullable', Rule::in(array_keys(Merchant::SETTLEMENT_CYCLES))], 'operation_id' => ['required', 'uuid']]);
        [$batch, $n] = $this->settlements->prepareBatch($request->user(), $data['cycle'] ?? null, $data['operation_id']);

        return redirect()->route('tenant.settlements.index', ['view' => $n ? 'open' : 'ready'])->with($n ? 'status' : 'error', $n ? trans_choice('{1} Batch :batch: 1 settlement prepared.|[2,*] Batch :batch: :count settlements prepared.', $n, ['batch' => $batch]) : __('No merchant in this group has cash to settle.'));
    }

    public function show(Request $request, Settlement $settlement): View
    {
        $this->authorizeSight($request, $settlement);
        $settlement->load('merchant', 'preparer', 'approver', 'items.collection.shipment', 'items.charge.shipment', 'items.invoice', 'payouts.bankAccount', 'payouts.branch', 'payouts.receiverAccount');

        return view('tenant.settlements.show', [
            's' => $settlement, 'rest' => $this->payouts->rest($settlement), 'operation' => (string) Str::uuid(), 'sources' => $this->places->options($request->user(), branches: false, currency: $settlement->currency) + $this->places->options($request->user(), banks: false),
            'accounts' => MerchantBankAccount::query()->where('merchant_id', $settlement->merchant_id)->where('currency', $settlement->currency)->where('status', 'checked')->get(),
        ]);
    }

    public function pdf(Request $request, Settlement $settlement, Document $document): Response
    {
        $this->authorizeSight($request, $settlement);
        // Before approval it is internal work and may still change.
        abort_unless(in_array($settlement->status, ['approved', 'part_paid', 'completed'], true), 404);

        return $document->pdf('tenant.settlements.pdf', $settlement->number, ['s' => $settlement->load('merchant', 'items.collection.shipment', 'items.charge.shipment', 'items.invoice', 'payouts')]);
    }

    public function approve(Request $request, Settlement $settlement): RedirectResponse
    {
        $this->authorizeSight($request, $settlement);
        $this->settlements->approve($request->user(), $settlement);

        return back()->with('status', __('Approved.'));
    }

    public function discard(Request $request, Settlement $settlement): RedirectResponse
    {
        $this->authorizeSight($request, $settlement);
        $this->settlements->discard($request->user(), $settlement, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']);

        return back()->with('status', __('Discarded. Everything in it can be settled again.'));
    }

    public function pay(Request $request, Settlement $settlement): RedirectResponse
    {
        $this->authorizeSight($request, $settlement);
        $data = $request->validate(['amount' => ['required', 'decimal:0,4', 'gt:0'], 'from' => ['required', 'string'], 'account' => ['nullable', 'string', 'size:26'], 'receiver' => ['nullable', 'string', 'max:160'], 'operation_id' => ['required', 'uuid']]);
        $amount = Money::of($data['amount'], $settlement->currency);
        $from = $this->places->find($request->user(), $data['from']);

        if ($from instanceof Branch) {
            $request->validate(['receiver' => ['required']], ['receiver.required' => __('Enter who receives the cash.')]);
            $this->payouts->settlementInCash($request->user(), $settlement, $amount, $from, $data['receiver'], $data['operation_id']);

            return back()->with('status', __('Paid out.'));
        }

        $request->validate(['account' => ['required']], ['account.required' => __('Choose the bank account of the merchant.')]);
        $this->payouts->order($request->user(), $settlement, $amount, $from, MerchantBankAccount::query()->where('ulid', $data['account'])->firstOrFail(), $data['operation_id']);

        return back()->with('status', __('Payout ordered. Send it to your bank, then confirm it with the reference.'));
    }

    public function payouts(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', Rule::in(['ordered', 'all'])]])['view'] ?? 'ordered';

        return view('tenant.settlements.payouts', [
            'view' => $view, 'payouts' => Payout::query()->visibleTo($request->user())->with('settlement', 'bankAccount', 'branch', 'receiverAccount', 'merchant', 'rider.user')->when($view === 'ordered', fn ($q) => $q->where('status', 'ordered'))->latest('id')->paginate(50)->withQueryString(),
            'banks' => BankAccount::query()->whereIn('id', Payout::query()->where('status', 'ordered')->select('bank_account_id'))->get(), 'today' => now($this->context->tenantOrFail()->timezone)->toDateString(),
        ]);
    }

    public function confirm(Request $request, Payout $payout): RedirectResponse
    {
        abort_unless(Payout::query()->visibleTo($request->user())->whereKey($payout->id)->exists(), 404);
        $data = $request->validate(['reference' => ['required', 'string', 'max:80'], 'paid_on' => ['required', 'date_format:Y-m-d']]);
        $this->payouts->confirm($request->user(), $payout, $data['reference'], $data['paid_on']);

        return back()->with('status', __('Confirmed.'));
    }

    public function fail(Request $request, Payout $payout): RedirectResponse
    {
        abort_unless(Payout::query()->visibleTo($request->user())->whereKey($payout->id)->exists(), 404);
        $this->payouts->fail($request->user(), $payout, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']);

        return back()->with('status', __('Recorded. The amount can be paid again.'));
    }

    /** A file with the ordered transfers of one bank account, to upload at the bank. */
    public function export(Request $request, Numbers $numbers): StreamedResponse
    {
        $bank = BankAccount::query()->where('ulid', $request->validate(['bank' => ['required', 'string', 'size:26']])['bank'])->firstOrFail();
        [$name, $rows] = DB::transaction(function () use ($bank, $numbers) {
            $rows = Payout::query()->with('receiverAccount', 'settlement')->where('status', 'ordered')->where('bank_account_id', $bank->id)->orderBy('id')->lockForUpdate()->get();
            $name = $numbers->next('batch');
            Payout::query()->whereKey($rows->modelKeys())->update(['export' => $name]);

            return [$name, $rows];
        });
        // A cell that starts like a formula would be run by a spreadsheet.
        $safe = fn (?string $v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'{$v}" : (string) $v;

        return response()->streamDownload(function () use ($rows, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}");
            fputcsv($out, ['Payout', 'Beneficiary', 'Bank', 'Account number', 'Bank code', 'Currency', 'Amount', 'Details'], escape: '');

            foreach ($rows as $p) {
                $a = $p->receiverAccount;
                fputcsv($out, [$p->number, $safe($p->payee), $safe($a?->bank_name), $safe($a?->account_number), $safe($a?->bank_code), $p->currency, bcadd($p->amount, '0', Money::minorDigits($p->currency)), $p->settlement?->number], escape: '');
            }
        }, "{$name}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Bank accounts of merchants that nobody has checked yet. */
    public function banks(Request $request): View
    {
        return view('tenant.settlements.banks', ['accounts' => MerchantBankAccount::query()->visibleTo($request->user())->with('merchant', 'checker')->orderByRaw("status = 'pending' DESC")->latest('id')->paginate(25)]);
    }

    public function check(Request $request, MerchantBankAccount $account): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['checked', 'rejected'])]]);
        DB::transaction(function () use ($request, $account, $data) {
            $a = MerchantBankAccount::query()->visibleTo($request->user())->lockForUpdate()->findOrFail($account->id);
            abort_if($a->status === 'retired' || $a->created_by === $request->user()->id, 422);
            $a->update(['status' => $data['status'], 'checked_by' => $request->user()->id, 'checked_at' => now()]);
            app(AuditLogger::class)->record("bank.{$data['status']}", "Bank account {$a->masked()} of {$a->merchant->business_name}: {$data['status']}", $a);
        });

        return back()->with('status', __('Saved.'));
    }

    private function authorizeSight(Request $request, Settlement $settlement): void
    {
        abort_unless(Settlement::query()->visibleTo($request->user())->whereKey($settlement->id)->exists(), 404);
    }
}
