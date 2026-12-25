<?php

namespace App\Modules\Finance\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Finance\Credit;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\MerchantBankAccount;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Settlement;
use App\Modules\Finance\Statement;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\PriceBook;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** What a merchant sees of its own money. */
class PortalFinanceController
{
    public function __construct(private readonly TenantContext $context, private readonly Statement $statement) {}

    public function money(Request $request, Ledger $ledger, Credit $credit): View
    {
        $merchant = $this->merchant($request);
        [$currency, $period] = MerchantAccountController::selection($request, $merchant, $this->statement);

        return view('portal.money', [
            'merchant' => $merchant, 'currency' => $currency, 'currencies' => $this->statement->currencies($merchant), 'period' => $period, 'statement' => $this->statement->of($merchant, $currency, $period), 'balances' => MerchantAccountController::balances($ledger, $merchant, $currency),
            'credit' => $credit->position($merchant), 'payments' => Payment::query()->where('merchant_id', $merchant->id)->where('is_reversed', false)->latest('id')->limit(10)->get(), 'cash' => CashCollection::query()->with('shipment', 'settled.settlement')->where('merchant_id', $merchant->id)->where('kind', 'delivery')->where('cod_amount', '>', 0)->where('state', '!=', 'reversed')->latest('id')->limit(25)->get(),
        ]);
    }

    public function settlements(Request $request): View
    {
        return view('portal.settlements', ['settlements' => $this->mine($request)->latest('id')->paginate(25)]);
    }

    public function settlement(Request $request, Settlement $settlement): View
    {
        abort_unless($this->mine($request)->whereKey($settlement->id)->exists(), 404);

        return view('portal.settlement', ['s' => $settlement->load('items.collection.shipment', 'items.charge.shipment', 'items.invoice', 'payouts.receiverAccount')]);
    }

    /** The prices that count for this merchant today: its contract, or the list for everyone. */
    public function prices(Request $request): View
    {
        $merchant = $this->merchant($request);
        $book = new PriceBook($this->context);
        $versions = collect($book->versionsFor($merchant->id, $merchant->currency ?? $this->context->tenantOrFail()->currency));
        $own = $versions->filter(fn ($v) => $v->getRelation('card')->merchant_id !== null);
        $shown = ($own->isEmpty() ? $versions->take(1) : $own)->values();
        $shown->each(fn ($v) => $v->loadMissing('rules.service', 'rules.fromZone', 'rules.toZone', 'rules.slabs', 'surcharges.zone'));

        return view('portal.prices', ['versions' => $shown, 'taxes' => $book->taxes]);
    }

    public function banks(Request $request): View
    {
        $merchant = $this->merchant($request);

        return view('portal.banks', ['accounts' => $merchant->bankAccounts()->where('status', '!=', 'retired')->get(), 'currencies' => (new PriceBook($this->context))->currencies(), 'merchant' => $merchant, 'mayEdit' => $request->user()->hasPermission('portal.profile')]);
    }

    /** A new account replaces the one in the same currency once staff have checked it. */
    public function saveBank(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'currency' => ['required', Rule::in((new PriceBook($this->context))->currencies())], 'holder' => ['required', 'string', 'max:160'], 'bank_name' => ['required', 'string', 'max:120'], 'account_number' => ['required', 'string', 'min:5', 'max:60', 'regex:/^[A-Za-z0-9 \-]+$/'], 'bank_code' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'current_password'],
        ], ['regex' => __('The :attribute is not valid.')], ['account_number' => __('account number')]);
        unset($data['password']);
        DB::transaction(function () use ($request, $data, $audit) {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($this->merchant($request)->id);
            $merchant->bankAccounts()->where('currency', $data['currency'])->where('status', 'pending')->update(['status' => 'retired']);

            if ($merchant->bankAccounts()->count() >= 50) {
                throw new DomainRuleViolation(__('Too many changes. Ask the company for help.'));
            }

            $account = MerchantBankAccount::create([...$data, 'merchant_id' => $merchant->id, 'created_by' => $request->user()->id]);
            $audit->record('bank.added', "{$merchant->business_name} entered the bank account {$account->masked()}", $account);
        });

        return back()->with('status', __('Saved. We check the details before the first payout.'));
    }

    private function merchant(Request $request): Merchant
    {
        return $request->user()->merchant;
    }

    /** @return Builder<Settlement> approved ones only; before that it is internal work */
    private function mine(Request $request)
    {
        return Settlement::query()->where('merchant_id', $this->merchant($request)->id)->whereIn('status', ['approved', 'part_paid', 'completed']);
    }
}
