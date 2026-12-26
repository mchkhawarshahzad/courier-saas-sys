<?php

namespace App\Modules\Returns\Http;

use App\Modules\Dispatch\Http\HandOverForm;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Returns\Models\ShipmentReturn;
use App\Modules\Returns\Returns;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReturnController
{
    /** What each tab of the list holds. */
    public const VIEWS = ['requested' => 'To decide', 'moving' => 'On the way', 'stock' => 'Ready to hand back', 'problem' => 'Problems', 'done' => 'Done'];

    public function __construct(private readonly Returns $returns, private readonly StatusMachine $machine) {}

    public function index(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', Rule::in(array_keys(self::VIEWS))]])['view'] ?? 'requested';
        $of = fn (string $view) => self::within(ShipmentReturn::query()->visibleTo($request->user()), $view);

        return view('tenant.returns.index', [
            'view' => $view, 'counts' => array_map(fn ($v) => $of($v)->count(), array_combine(array_diff(array_keys(self::VIEWS), ['done']), array_diff(array_keys(self::VIEWS), ['done']))),
            'returns' => $of($view)->with(['shipment.merchant', 'shipment.location', 'shipment.origin', 'requester', 'reverse', 'exchange'])->withCount('pieces')->orderBy('id', $view === 'done' ? 'desc' : 'asc')->paginate(25)->withQueryString(),
            'statuses' => $this->machine->statuses(),
        ]);
    }

    public function show(ShipmentReturn $return): View
    {
        return view('tenant.returns.show', [
            'return' => $return->load(['shipment.merchant', 'shipment.origin', 'shipment.location', 'shipment.parent', 'pieces', 'requester', 'decider', 'reverse', 'exchange']), 'statuses' => $this->machine->statuses(),
            'operation' => (string) Str::uuid(), 'settings' => DeliverySettings::current(),
        ]);
    }

    public function store(Request $request, Shipment $shipment): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(ShipmentReturn::KINDS))], 'reason' => ['required', Rule::in(array_keys(ShipmentReturn::REASONS))], 'note' => ['nullable', 'string', 'max:400'],
            'charge' => ['nullable', 'decimal:0,4', 'min:0'], 'pieces' => ['nullable', 'array'], 'pieces.*' => ['string', 'max:60'],
        ]);
        $return = $this->returns->ask($request->user(), $shipment, $data);

        return redirect()->route('tenant.returns.show', $return)->with('status', $return->refresh()->status === 'authorised' ? __('Return authorised.') : __('Return asked for. Someone with the right to decide must authorise it.'));
    }

    public function decide(Request $request, ShipmentReturn $return): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['authorise', 'decline'])], 'charge' => ['nullable', 'decimal:0,4', 'min:0'], 'note' => ['nullable', 'string', 'max:400', 'required_if:decision,decline']], ['note.required_if' => __('Give the reason.')]);
        $data['decision'] === 'authorise' ? $this->returns->authorise($request->user(), $return, $data['charge'] ?? null) : $this->returns->decline($request->user(), $return, $data['note']);

        return back()->with('status', $data['decision'] === 'authorise' ? __('Return authorised.') : __('Return declined.'));
    }

    public function handOver(Request $request, ShipmentReturn $return): RedirectResponse
    {
        $this->returns->handOver($request->user(), $return, HandOverForm::read($request));

        return back()->with('status', __('Handed back to the sender.'));
    }

    /** The merchant's own list, in the portal. */
    public function mine(Request $request): View
    {
        return view('portal.returns', [
            'returns' => ShipmentReturn::query()->visibleTo($request->user())->with(['shipment', 'reverse'])->withCount('pieces')->latest('id')->paginate(25), 'statuses' => $this->machine->statuses(),
        ]);
    }

    public function answer(Request $request, ShipmentReturn $return): RedirectResponse
    {
        abort_unless($request->user()->type === UserType::Merchant, 404);
        $data = $request->validate(['answer' => ['required', Rule::in(array_keys(ShipmentReturn::ANSWERS))], 'note' => ['nullable', 'string', 'max:400', 'required_if:answer,problem']], ['note.required_if' => __('Describe the problem.')]);
        $this->returns->answer($request->user(), $return, $data['answer'] === 'confirmed', $data['note'] ?? null);

        return back()->with('status', $data['answer'] === 'confirmed' ? __('Thank you. The return is confirmed.') : __('Thank you. We will look into it.'));
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Builder<ShipmentReturn>
     *
     * @param  T  $query
     * @return T
     */
    public static function within($query, string $view)
    {
        $back = fn ($q) => $q->where('category', 'returning')->whereNotNull('current_branch_id')->whereColumn('current_branch_id', 'origin_branch_id');

        return match ($view) {
            'requested' => $query->where('status', 'requested'),
            'stock' => $query->where('status', 'authorised')->whereHas('shipment', $back),
            'moving' => $query->where('status', 'authorised')->whereDoesntHave('shipment', $back),
            'problem' => $query->where('merchant_answer', 'problem'),
            default => $query->whereIn('status', ['completed', 'declined', 'cancelled']),
        };
    }
}
