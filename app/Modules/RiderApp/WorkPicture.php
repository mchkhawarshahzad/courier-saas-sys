<?php

namespace App\Modules\RiderApp;

use App\Core\Money\Money;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\CashDifference;
use App\Modules\Finance\Models\CashTransfer;
use App\Modules\Finance\RiderCash;
use App\Modules\Finance\ShipmentMoney;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;

/** The rider's work as the app keeps it, complete enough for a day without a connection. */
class WorkPicture
{
    public function __construct(private readonly TenantContext $context, private readonly RiderCash $cash, private readonly ShipmentMoney $money) {}

    /** @return array<string, mixed> */
    public function of(Rider $rider): array
    {
        $tenant = $this->context->tenantOrFail();
        $today = now($tenant->timezone)->toDateString();
        // Runs of the last day stay visible, so a rider sees that what was sent has arrived.
        $runs = $rider->runs()->reorder('date')->orderBy('id')->where(fn ($q) => $q->where('status', '!=', 'finished')->orWhere('finished_at', '>', now()->subHours(18)))
            ->with(['vehicle', 'stops' => fn ($q) => $q->where('status', '!=', 'dropped'), 'stops.shipment.pieces', 'stops.shipment.service', 'stops.request.address', 'stops.request.merchant', 'stops.attempts.proof'])->get();
        $next = $rider->shifts()->whereNull('checked_in_at')->where('ends_at', '>', now())->first();
        $settings = DeliverySettings::current();

        return [
            'company' => ['name' => $tenant->name, 'timezone' => $tenant->timezone, 'today' => $today, 'currency' => $tenant->currency, 'map_tiles' => config('platform.map_tiles')],
            'rider' => [
                'id' => $rider->user->ulid, 'user' => $rider->user_id, 'name' => $rider->user->name, 'email' => $rider->user->email, 'code' => $rider->employee_code, 'vehicle' => $rider->vehicle?->title(),
                'pickups' => $rider->may('pickup'), 'deliveries' => $rider->may('delivery'),
                'branch' => ['name' => $rider->branch->name, 'phone' => $rider->branch->phone, 'position' => $rider->branch->latitude === null ? null : [(float) $rider->branch->latitude, (float) $rider->branch->longitude]],
            ],
            'duty' => [
                'state' => $rider->availability(), 'since' => $this->time($rider->duty?->checked_in_at), 'until' => $this->time($rider->duty?->ends_at),
                'next' => $next ? [$this->time($next->starts_at), $this->time($next->ends_at)] : null,
            ],
            'rules' => [
                'proofs' => $settings->required(), 'windows' => Shipment::PICKUP_WINDOWS, 'relations' => array_map(fn ($l) => __($l), ProofOfDelivery::RELATIONS),
                'reasons' => array_map(fn ($kind) => array_map(fn ($r) => __($r[0]), $kind), DeliveryAttempt::REASONS),
            ],
            'runs' => $runs->map(fn (Run $r) => [
                'id' => $r->ulid, 'number' => $r->number, 'date' => $r->date->toDateString(), 'status' => $r->status, 'vehicle' => $r->vehicle?->title(),
                'started_at' => $this->time($r->started_at), 'finished_at' => $this->time($r->finished_at), 'stops' => $r->stops->map(fn (RunStop $s) => $this->stop($s, $rider->user_id))->values(),
            ])->values(),
            'cash' => $this->cash($rider),
            'notices' => RiderAction::query()->with('stop.shipment', 'stop.request.address')->where('rider_id', $rider->id)->where(fn ($q) => $q->where('status', 'refused')->orWhere(fn ($q) => $q->whereNotNull('settled_at')->where('settled_at', '>', now()->subDays(3))))->orderByDesc('id')->limit(30)->get()
                ->map(fn (RiderAction $a) => ['uuid' => $a->uuid, 'kind' => $a->kind, 'at' => $this->time($a->happened_at), 'status' => $a->status, 'message' => $a->message, 'answer' => $a->settled_note, 'about' => $a->stop?->shipment->tracking_no ?? $a->stop?->place()['name']])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function stop(RunStop $stop, int $user): array
    {
        $s = $stop->shipment;
        $last = $stop->attempts->last();
        $proof = $last?->proof;

        return [
            'id' => $stop->ulid, 'kind' => $stop->kind, 'status' => $stop->status, ...$stop->place(), 'priority' => (bool) $s?->is_priority, 'instructions' => $s?->instructions,
            'arrives_at' => $stop->isOpen() ? $this->time($stop->arrives_at) : null, 'late' => $stop->willBeLate(),
            'number' => $s?->tracking_no, 'service' => $s?->service->name, 'weight' => $s?->actual_weight, 'cod' => $s !== null && $stop->kind === 'delivery' && ! $s->money('cod_amount')->isZero(),
            'exchange' => $s?->relation === 'exchange', 'code_by_email' => (bool) $s?->receiver_email,
            'merchant' => $stop->request?->merchant?->business_name, 'expected_parcels' => $stop->request?->parcels, 'note' => $stop->request?->reason,
            'pieces' => $s === null ? [] : $s->pieces->map(fn (ShipmentPiece $p) => ['code' => $p->barcode, 'at' => $p->holder_type, 'mine' => $p->holder_type === 'person' && (int) $p->holder_id === $user])->values(),
            'due' => $s && $stop->isOpen() ? $this->due($stop, $s) : null,
            'result' => $stop->isOpen() ? null : [
                'at' => $this->time($stop->closed_at), 'outcome' => $last->outcome ?? $stop->status, 'reason' => $last?->reason ? __($last->reasonLabel()) : null, 'note' => $last->note ?? $stop->note, 'recipient' => $proof?->recipient, 'parcels' => $last?->parcels,
                'collected' => $proof ? $this->amount(Money::of($proof->amount_collected, $proof->currency)) : null,
            ],
        ];
    }

    /** @return array{currency: string, digits: int, total: string, least: string}|null what to take at the door; "least" when only some pieces are taken */
    private function due(RunStop $stop, Shipment $shipment): ?array
    {
        if ($stop->kind === 'pickup') {
            $total = $least = $shipment->payment_method === 'sender_cash' ? $shipment->money('total_amount') : Money::zero($shipment->currency);
        } else {
            $due = $this->money->due($shipment, $stop->kind === 'return');
            [$total, $least] = [$due['total'], $due['total']->minus($due['cod'])];
        }

        return $total->isZero() ? null : ['currency' => $shipment->currency, 'digits' => Money::minorDigits($shipment->currency), 'total' => $total->amount(), 'least' => $least->amount()];
    }

    /** @return array<string, mixed> */
    private function cash(Rider $rider): array
    {
        $all = $this->cash->of($rider);

        return [
            'held' => $all['held']->map(fn ($rows, $currency) => [
                'currency' => $currency, 'digits' => Money::minorDigits($currency), 'total' => $rows->reduce(fn (Money $sum, CashCollection $c) => $sum->plus($c->money('amount')), Money::zero($currency))->amount(),
                'items' => $rows->map(fn (CashCollection $c) => ['id' => $c->ulid, 'number' => $c->shipment->tracking_no, 'kind' => $c->kind, 'at' => $this->time($c->collected_at), 'amount' => $c->money('amount')->amount()])->values(),
            ])->values(),
            'pay' => $this->amount($all['pay']), 'missing' => $all['missing']->map(fn ($b) => $this->amount($b->money()))->values(),
            'handed_in' => $all['transfers']->map(fn (CashTransfer $t) => [
                'number' => $t->number, 'at' => $this->time($t->sent_at), 'to' => $t->to?->name, 'amount' => $this->amount($t->money('amount')), 'counted' => $t->status !== 'sent',
                'difference' => $t->difference ? $this->amount($t->difference->money('amount')) : null, 'decision' => $t->difference ? __(CashDifference::STATES[$t->difference->status][0]) : null,
            ])->values(),
        ];
    }

    /** @return array{currency: string, digits: int, amount: string} */
    private function amount(Money $money): array
    {
        return ['currency' => $money->currency, 'digits' => Money::minorDigits($money->currency), 'amount' => $money->amount()];
    }

    private function time(?Carbon $time): ?string
    {
        return $time?->utc()->toIso8601String();
    }
}
