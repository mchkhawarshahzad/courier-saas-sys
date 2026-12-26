<?php

namespace App\Modules\Merchants\Http;

use App\Modules\Merchants\MerchantRequests;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\StatusMachine;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff answer what merchants ask for. Each kind needs the permission of the step it leads to. */
class RequestController
{
    public function __construct(private readonly MerchantRequests $requests) {}

    public function index(Request $request, StatusMachine $machine): View
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['open', 'accepted', 'all'])], 'kind' => ['nullable', Rule::in(array_keys(ShipmentRequest::KINDS))]]);
        $status = $filters['status'] ?? 'open';

        return view('tenant.requests', [
            'status' => $status, 'kind' => $filters['kind'] ?? null, 'statuses' => $machine->statuses(),
            'requests' => ShipmentRequest::query()->visibleTo($request->user())->with(['merchant', 'user', 'address', 'shipments', 'decider'])
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
                ->orderBy('id', $status === 'all' ? 'desc' : 'asc')->paginate(20)->withQueryString(),
        ]);
    }

    public function decide(Request $request, ShipmentRequest $merchantRequest): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'decline', 'complete'])],
            'reply' => ['nullable', 'string', 'max:500', 'required_if:decision,decline'],
        ], ['reply.required_if' => __('Tell the merchant why.')]);

        match ($data['decision']) {
            'accept' => $this->requests->accept($request->user(), $merchantRequest, $data['reply'] ?? null),
            'decline' => $this->requests->decline($request->user(), $merchantRequest, $data['reply']),
            default => $this->requests->complete($request->user(), $merchantRequest),
        };

        return back()->with('status', __(['accept' => 'Request accepted.', 'decline' => 'Request declined.', 'complete' => 'Pickup closed.'][$data['decision']]));
    }
}
