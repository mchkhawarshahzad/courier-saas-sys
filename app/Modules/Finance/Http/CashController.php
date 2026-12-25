<?php

namespace App\Modules\Finance\Http;

use App\Core\Money\Money;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Accounts;
use App\Modules\Finance\CashDesk;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\Models\LedgerBalance;
use App\Modules\Finance\Payouts;
use App\Modules\Finance\Places;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The till of a branch: cash of riders, what is on the way, and differences. */
class CashController
{
    public function __construct(private readonly CashDesk $desk, private readonly BranchAccess $access, private readonly Accounts $accounts, private readonly Places $places, private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $branches = $this->access->workplaces($user);
        $branch = $branches->firstWhere('ulid', $request->query('branch')) ?? $branches->first();
        $ids = $branch ? [$branch->id] : [];
        $riders = Rider::query()->visibleTo($user)->with('user')->whereIn('branch_id', $ids)->get()->keyBy('id');
        $held = CashCollection::query()->where('state', 'rider')->whereIn('rider_id', $riders->keys())->groupBy('rider_id', 'currency')->selectRaw('rider_id, currency, SUM(amount) as amount, COUNT(*) as n, MIN(collected_at) as since')->toBase()->get();

        return view('tenant.cash.index', [
            'branches' => $branches, 'branch' => $branch, 'till' => $this->balances('branch_cash', $ids), 'awaiting' => $this->balances('awaiting_count', $ids), 'moving' => $this->balances('cash_in_transit', $ids),
            'held' => $held, 'riders' => $riders, 'pay' => $this->balances('rider_pay', $riders->keys()->all())->keyBy('party_id'),
            'toCount' => CashTransfer::query()->with('rider.user')->withCount('collections')->where('status', 'sent')->where('kind', 'handover')->whereIn('to_branch_id', $ids)->oldest('id')->get(),
            'arriving' => CashTransfer::query()->with('from', 'to', 'bankAccount')->where('status', 'sent')->where('kind', 'remittance')->where(fn ($q) => $q->whereIn('to_branch_id', $ids)->orWhereIn('from_branch_id', $ids))->oldest('id')->get(),
            'differences' => CashDifference::query()->with('transfer', 'rider.user')->where('status', 'open')->whereIn('branch_id', $ids)->oldest('id')->get(),
            'senders' => CashCollection::query()->with('shipment')->whereNull('merchant_id')->where('cod_amount', '>', 0)->whereIn('state', CashCollection::COUNTED)->whereIn('branch_id', $ids)->whereDoesntHave('payout')->oldest('id')->limit(50)->get(),
            'targets' => array_diff_key($this->places->options($user), $branch ? ["branch:{$branch->ulid}" => 1] : []), 'others' => Branch::query()->whereKeyNot($ids)->where('is_active', true)->orderBy('code')->get(),
            'operation' => (string) Str::uuid(), 'currency' => $this->context->tenantOrFail()->currency, 'sources' => $this->places->options($user),
        ]);
    }

    public function transfers(Request $request): View
    {
        $filters = $request->validate(['kind' => ['nullable', Rule::in(['handover', 'remittance'])], 'q' => ['nullable', 'string', 'max:80']]);

        return view('tenant.cash.transfers', [
            'filters' => $filters, 'transfers' => CashTransfer::query()->visibleTo($request->user())->with('rider.user', 'from', 'to', 'bankAccount', 'difference')
                ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', $v)->orWhere('reference', $v)))->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function transfer(Request $request, CashTransfer $transfer): View
    {
        $this->authorizeSight($request, $transfer);

        return view('tenant.cash.transfer', ['t' => $transfer->load('rider.user', 'from', 'to', 'bankAccount', 'sender', 'receiver', 'difference.decider', 'collections.shipment.merchant')]);
    }

    public function take(Request $request): RedirectResponse
    {
        $data = $request->validate(['rider' => ['required', 'string'], 'branch' => ['required', 'string'], 'currency' => ['required', 'string', 'size:3'], 'operation_id' => ['required', 'uuid']]);
        $rider = Rider::query()->visibleTo($request->user())->where('ulid', $data['rider'])->firstOrFail();
        $branch = $this->access->workplaces($request->user())->firstWhere('ulid', $data['branch']) ?? abort(404);
        $transfer = $this->desk->handOver($request->user(), $rider, $branch, $data['currency'], null, $data['operation_id']);

        return redirect()->route('tenant.cash.transfers.show', $transfer);
    }

    public function count(Request $request, CashTransfer $transfer): RedirectResponse
    {
        $this->authorizeSight($request, $transfer);
        abort_unless($request->user()->hasPermission($transfer->bank_account_id ? 'finance.post' : 'cash.handle'), 403);
        $data = $request->validate(['counted' => ['required', 'decimal:0,4', 'min:0', 'max:999999999999'], 'note' => ['nullable', 'string', 'max:300']], attributes: ['counted' => __('amount')]);
        $transfer->kind === 'handover' ? $this->desk->count($request->user(), $transfer, $data['counted'], $data['note'] ?? null) : $this->desk->receive($request->user(), $transfer, $data['counted'], $data['note'] ?? null);

        return back()->with('status', $transfer->difference()->exists() ? __('Counted. The difference waits for a decision.') : __('Counted. The amount is right.'));
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['from' => ['required', 'string'], 'to' => ['required', 'string'], 'currency' => ['required', 'string', 'size:3'], 'amount' => ['required', 'decimal:0,4', 'gt:0', 'max:999999999999'], 'reference' => ['nullable', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:300'], 'operation_id' => ['required', 'uuid']]);
        $from = $this->access->workplaces($request->user())->firstWhere('ulid', $data['from']) ?? abort(404);
        // Cash may go to any branch, also one this person does not work at.
        $to = str_starts_with($data['to'], 'branch:') ? Branch::query()->where('is_active', true)->where('ulid', substr($data['to'], 7))->firstOrFail() : $this->places->find($request->user(), $data['to']);
        $transfer = $this->desk->send($request->user(), $from, $to, Money::of($data['amount'], $data['currency']), $data['reference'] ?? null, $data['note'] ?? null, $data['operation_id']);

        return redirect()->route('tenant.cash.transfers.show', $transfer)->with('status', __('Sent. The other side confirms what arrives.'));
    }

    public function decide(Request $request, CashDifference $difference): RedirectResponse
    {
        abort_unless($this->access->sees($request->user(), $difference->branch_id), 404);
        $data = $request->validate(['decision' => ['required', Rule::in(array_keys(CashDesk::decisions($difference)))], 'note' => ['nullable', 'string', 'max:300']]);
        $this->desk->decide($request->user(), $difference, $data['decision'], $data['note'] ?? null);

        return back()->with('status', __('Decision recorded.'));
    }

    public function paySender(Request $request, CashCollection $collection, Payouts $payouts): RedirectResponse
    {
        abort_unless($this->access->sees($request->user(), $collection->branch_id), 404);
        $data = $request->validate(['from' => ['required', 'string'], 'receiver' => ['required', 'string', 'max:160'], 'reference' => ['nullable', 'string', 'max:80'], 'operation_id' => ['required', 'uuid']]);
        $payouts->sender($request->user(), $collection, $this->places->find($request->user(), $data['from']), $data['receiver'], $data['reference'] ?? null, $data['operation_id']);

        return back()->with('status', __('Paid out.'));
    }

    public function payRider(Request $request, Rider $rider, Payouts $payouts): RedirectResponse
    {
        abort_unless(Rider::query()->visibleTo($request->user())->whereKey($rider->id)->exists(), 404);
        $data = $request->validate(['from' => ['required', 'string'], 'reference' => ['nullable', 'string', 'max:80'], 'operation_id' => ['required', 'uuid']]);
        $payouts->rider($request->user(), $rider, $this->places->find($request->user(), $data['from']), $data['reference'] ?? null, $data['operation_id']);

        return back()->with('status', __('Paid out.'));
    }

    /** The rider's own page. */
    public function mine(Request $request, Ledger $ledger): View
    {
        $rider = Rider::query()->with('branch')->where('user_id', $request->user()->id)->firstOrFail();

        return view('rider.cash', [
            'rider' => $rider, 'operation' => (string) Str::uuid(), 'held' => CashCollection::query()->with('shipment')->where('rider_id', $rider->id)->where('state', 'rider')->orderBy('id')->get()->groupBy('currency'),
            'transfers' => CashTransfer::query()->with('to', 'difference')->where('rider_id', $rider->id)->latest('id')->limit(15)->get(),
            'pay' => $ledger->balance('rider_pay', $this->context->tenantOrFail()->currency, $rider->id), 'missing' => $this->balances('rider_differences', [$rider->id])->filter(fn (LedgerBalance $b) => $b->amount > 0),
        ]);
    }

    public function handIn(Request $request): RedirectResponse
    {
        $rider = Rider::query()->with('branch', 'user')->where('user_id', $request->user()->id)->firstOrFail();
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'], 'collections' => ['required', 'array', 'min:1', 'max:500'], 'collections.*' => ['string', 'size:26'], 'operation_id' => ['required', 'uuid']]);
        $transfer = $this->desk->handOver($request->user(), $rider, $rider->branch, $data['currency'], $data['collections'], $data['operation_id']);

        return back()->with('status', __('Handed in: :amount. The branch counts it now.', ['amount' => $transfer->money('amount')->format()]));
    }

    /**
     * @param  list<int>  $parties
     * @return Collection<int, LedgerBalance>
     */
    private function balances(string $purpose, array $parties)
    {
        return LedgerBalance::query()->with('account')->where('ledger_account_id', $this->accounts->get($purpose)->id)->whereIn('party_id', $parties)->where('amount', '!=', 0)->orderBy('currency')->get();
    }

    private function authorizeSight(Request $request, CashTransfer $transfer): void
    {
        abort_unless(CashTransfer::query()->visibleTo($request->user())->whereKey($transfer->id)->exists(), 404);
    }
}
