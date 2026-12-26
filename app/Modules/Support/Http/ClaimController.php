<?php

namespace App\Modules\Support\Http;

use App\Modules\Finance\Places;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\Ticket;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClaimController
{
    public function __construct(private readonly Claims $claims) {}

    public function index(Request $request): View
    {
        $f = $request->validate(['state' => ['nullable', Rule::in(array_keys(Claim::STATES))], 'kind' => ['nullable', Rule::in(array_keys(Claim::KINDS))]]);
        $seen = fn () => Claim::query()->whereHas('ticket', fn ($q) => $q->visibleTo($request->user()));

        return view('tenant.support.claims', [
            'rows' => $seen()->with('ticket', 'shipment', 'merchant')->when($f['state'] ?? null, fn ($q, $s) => $q->where('state', $s))->when($f['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))->orderByRaw("FIELD(state, 'submitted', 'approved') = 0")->orderByDesc('id')->paginate(30)->withQueryString(),
            'filters' => $f, 'sums' => $seen()->toBase()->whereIn('state', ['submitted', 'approved', 'paid'])->groupBy('state', 'currency')->selectRaw('state, currency, COUNT(*) AS n, SUM(COALESCE(approved, claimed)) AS amount')->get()->groupBy('state'),
        ]);
    }

    public function decide(Request $request, Claim $claim): RedirectResponse
    {
        $this->authorizeSight($request, $claim);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'decline'])], 'amount' => ['nullable', 'required_if:decision,approve', 'decimal:0,4', 'gt:0', 'lt:1000000000'], 'note' => ['nullable', 'required_if:decision,decline', 'string', 'max:500']], ['note.required_if' => __('Say why. The customer reads it.')]);
        $data['decision'] === 'approve' ? $this->claims->approve($claim, $request->user(), $data['amount'], $data['note'] ?? null) : $this->claims->decline($claim, $request->user(), $data['note']);

        return back()->with('status', $data['decision'] === 'approve' ? __('Accepted. It waits to be paid.') : __('Declined.'));
    }

    public function pay(Request $request, Claim $claim, Places $places): RedirectResponse
    {
        $this->authorizeSight($request, $claim);
        $data = $request->validate(['from' => [Rule::requiredIf($claim->merchant_id === null), 'nullable', 'string'], 'payee' => ['nullable', 'string', 'max:160'], 'reference' => ['nullable', 'string', 'max:80'], 'operation_id' => ['required', 'uuid']]);
        $this->claims->pay($claim, $request->user(), $claim->merchant_id === null ? $places->find($request->user(), $data['from']) : null, $data['payee'] ?? null, $data['reference'] ?? null, $data['operation_id']);

        return back()->with('status', $claim->merchant_id === null ? __('Paid.') : __('Credited to the merchant.'));
    }

    public function unpay(Request $request, Claim $claim): RedirectResponse
    {
        $this->authorizeSight($request, $claim);
        $this->claims->unpay($claim, $request->user(), $request->validate(['reason' => ['required', 'string', 'max:200']])['reason']);

        return back()->with('status', __('The payment is taken back.'));
    }

    private function authorizeSight(Request $request, Claim $claim): void
    {
        abort_unless(Ticket::query()->visibleTo($request->user())->whereKey($claim->ticket_id)->exists(), 404);
    }
}
