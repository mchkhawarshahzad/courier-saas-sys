<?php

namespace App\Modules\RiderApp\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Entitlements;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Finance\CashDesk;
use App\Modules\RiderApp\ActionInbox;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Track;
use App\Modules\RiderApp\Uploads;
use App\Modules\RiderApp\WorkPicture;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

class RiderApiController
{
    /** Everything the app needs for the day. Answers 304 when nothing changed. */
    public function work(Request $request, WorkPicture $picture, Entitlements $entitlements, TenantContext $context): BaseResponse
    {
        if (! $entitlements->allows($context->tenantOrFail(), 'mobile_app')) {
            return RiderApi::refuse(403, 'plan', __('The rider app is not part of this company\'s plan. Use the rider page in your browser.'));
        }

        $response = response()->json($picture->of($this->rider($request)));
        $response->setEtag(sha1((string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function upload(Request $request, Uploads $uploads): Response
    {
        $data = $request->validate(['uuid' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['signature', 'photo'])], 'file' => ['required', 'file', 'max:8192', $request->input('kind') === 'signature' ? 'mimes:png' : 'mimes:jpg,jpeg,png,webp', Rule::dimensions()->maxWidth(8000)->maxHeight(8000)]]);
        $uploads->keep($this->rider($request), strtolower($data['uuid']), $data['kind'], $data['file']);

        return response()->noContent();
    }

    public function actions(Request $request, ActionInbox $inbox): JsonResponse
    {
        $data = $request->validate([
            'clock' => ['required', 'date'], 'attended' => ['nullable', 'boolean'], 'actions' => ['required', 'array', 'min:1', 'max:50'],
            'actions.*.uuid' => ['required', 'uuid'], 'actions.*.kind' => ['required', Rule::in(array_keys(RiderAction::KINDS))], 'actions.*.at' => ['required', 'date'], 'actions.*.data' => ['present', 'array'],
        ]);

        return response()->json(['results' => $inbox->receive($this->rider($request), $request->attributes->get('device'), Carbon::parse($data['clock']), (bool) ($data['attended'] ?? false), array_values($data['actions']))]);
    }

    public function positions(Request $request, Track $track): JsonResponse
    {
        $data = $request->validate([
            'clock' => ['required', 'date'], 'points' => ['required', 'array', 'min:1', 'max:500'], 'points.*.at' => ['required', 'date'],
            'points.*.latitude' => ['required', 'numeric', 'between:-90,90'], 'points.*.longitude' => ['required', 'numeric', 'between:-180,180'], 'points.*.accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json(['kept' => $track->add($this->rider($request), Carbon::parse($data['clock']), array_values($data['points']))]);
    }

    public function code(Request $request, RunStop $stop, Dispatcher $dispatcher, DeliveryCodes $codes): JsonResponse
    {
        $stop->load('run.rider', 'shipment');
        $dispatcher->authorize($request->user(), $stop->run, own: true);

        if ($stop->shipment === null || ! $stop->isOpen() || $stop->run->status !== 'started') {
            throw new DomainRuleViolation(__('This stop already has a result.'));
        }

        if (! $codes->send($stop->shipment)) {
            throw new DomainRuleViolation(__('The receiver cannot be reached by message. Ask your branch to read out a code.'));
        }

        return response()->json(['message' => __('A new code is on its way to the receiver.')]);
    }

    /** Every result of this rider, newest first. */
    public function history(Request $request): JsonResponse
    {
        $data = $request->validate(['before' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:60']]);
        $rows = DeliveryAttempt::query()->with('proof', 'shipment', 'stop.request.address', 'stop.shipment')->where('rider_id', $this->rider($request)->id)
            ->when($data['before'] ?? null, fn ($q, $id) => $q->where('id', '<', $id))
            ->when($data['q'] ?? null, fn ($q, $v) => $q->whereHas('shipment', fn ($q) => $q->where('tracking_no', strtoupper(trim($v)))->orWhere('receiver_name', 'like', addcslashes($v, '%_\\').'%')))
            ->orderByDesc('id')->limit(31)->get();

        return response()->json(['more' => $rows->count() > 30, 'items' => $rows->take(30)->map(function (DeliveryAttempt $a) {
            $place = $a->stop?->place();
            $proof = $a->proof?->voided_at === null ? $a->proof : null;

            return [
                'id' => $a->id, 'at' => $a->occurred_at->toIso8601String(), 'kind' => $a->kind, 'outcome' => $a->outcome, 'number' => $a->shipment?->tracking_no, 'name' => $place['name'] ?? null, 'lines' => $place['lines'] ?? [],
                'reason' => $a->reason ? __($a->reasonLabel()) : null, 'note' => $a->note, 'parcels' => $a->parcels, 'recipient' => $proof?->recipient,
                'collected' => $proof && ! Money::of($proof->amount_collected, $proof->currency)->isZero() ? Money::of($proof->amount_collected, $proof->currency)->format() : null,
                'signature' => $proof?->signature_file_id !== null, 'photo' => $proof?->photo_file_id !== null,
            ];
        })->values()]);
    }

    public function proof(Request $request, int $attempt, string $kind, TenantStorage $storage): BaseResponse
    {
        $proof = DeliveryAttempt::query()->with("proof.{$kind}")->where('rider_id', $this->rider($request)->id)->findOrFail($attempt)->proof;

        return $storage->response($proof?->voided_at === null && $proof?->{$kind} ? $proof->{$kind} : abort(404));
    }

    public function handIn(Request $request, CashDesk $desk): JsonResponse
    {
        $rider = $this->rider($request);
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'], 'collections' => ['required', 'array', 'min:1', 'max:500'], 'collections.*' => ['string', 'size:26'], 'operation_id' => ['required', 'uuid']]);
        $transfer = $desk->handOver($request->user(), $rider, $rider->branch, $data['currency'], $data['collections'], $data['operation_id']);

        return response()->json(['message' => __('Handed in: :amount. The branch counts it now.', ['amount' => $transfer->money('amount')->format()]), 'number' => $transfer->number]);
    }

    private function rider(Request $request): Rider
    {
        return $request->attributes->get('rider');
    }
}
