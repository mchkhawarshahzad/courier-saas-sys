<?php

namespace App\Modules\Sla;

use App\Core\Support\WorkingTime;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Modules\Sla\Models\ShipmentSla;
use App\Modules\Sla\Models\SlaPolicy;
use App\Modules\Support\Models\ClosedDay;
use App\Modules\Support\Models\SupportSettings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Promises of service. A shipment keeps the one it was booked with; everything after that is counted from its history. */
class Slas
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param  array<string, Shipment>  $shipments  just booked, in one transaction with them */
    public function booked(array $shipments): void
    {
        $policies = SlaPolicy::query()->where('is_active', true)->orderByDesc('id')->get();

        if ($policies->isEmpty()) {
            return;
        }

        $rows = [];

        foreach ($shipments as $s) {
            foreach (array_keys(SlaPolicy::KINDS) as $kind) {
                $best = $policies->where('kind', $kind)->filter(fn (SlaPolicy $p) => $p->fit($s) !== null)->sortByDesc(fn (SlaPolicy $p) => $p->fit($s))->first();

                if ($best && ! in_array($s->relation, ['reverse', 'return'], true)) {
                    $rows[] = [
                        'tenant_id' => $s->tenant_id, 'shipment_id' => $s->id, 'sla_policy_id' => $best->id, 'kind' => $kind, 'starts' => $best->starts, 'hours' => $best->hours, 'skip_holds' => $best->skip_holds, 'skip_closed_days' => $best->skip_closed_days,
                        'state' => $best->starts === 'booking' ? 'running' : 'waiting', 'started_at' => $start = $best->starts === 'booking' ? $s->created_at : null, 'due_at' => $start ? $this->clock($best->skip_closed_days)->add($start, $best->hours * 60) : null, 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('shipment_slas')->insert($chunk);
        }
    }

    /** After every change of status, corrections included. The caller has locked the shipment. */
    public function moved(Shipment $shipment): void
    {
        $promises = ShipmentSla::query()->where('shipment_id', $shipment->id)->get();

        if ($promises->isNotEmpty()) {
            $events = ShipmentEvent::query()->where('shipment_id', $shipment->id)->whereIn('kind', ['status', 'correction'])->orderBy('occurred_at')->orderBy('id')->get();
            $promises->each(fn (ShipmentSla $p) => $p->update($this->count($p, $shipment, $events)));
        }
    }

    /** Writes down once which promises were missed while nothing happened. */
    public function watch(): int
    {
        return ShipmentSla::query()->whereNull('breached_at')->where('due_at', '<', now())->where(fn ($q) => $q->where('state', 'running')->orWhere(fn ($q) => $q->where('state', 'held')->whereColumn('due_at', '<', 'held_at')))->update(['breached_at' => now()]);
    }

    /**
     * @param  iterable<ShipmentEvent>  $events  from the oldest
     * @return array<string, mixed>
     */
    private function count(ShipmentSla $p, Shipment $shipment, iterable $events): array
    {
        $clock = $this->clock($p->skip_closed_days);
        $start = $p->starts === 'booking' ? $shipment->created_at : null;
        [$held, $minutes, $ended, $how] = [null, 0, null, null];
        $before = [$ended, $how, $start, $held];

        foreach ($events as $e) {
            $c = $e->category;

            // The step before did not happen after all, nor what it began or ended.
            if ($e->kind === 'correction') {
                [$ended, $how, $start, $held] = $before;
            }

            $before = [$ended, $how, $start, $held];

            if ($start === null && ($e->to_status === 'picked_up' || in_array($c, [C::Facility, C::Transit, C::OutForDelivery], true))) {
                $start = $e->occurred_at;
            }

            if ($ended !== null) {
                continue;
            }

            if ($c === C::Held) {
                $held ??= $p->skip_holds ? $e->occurred_at : null;
            } elseif ($held !== null) {
                $minutes += $start === null ? 0 : $clock->between($held->max($start), $e->occurred_at);
                $held = null;
            }

            [$ended, $how] = match (true) {
                $c === C::Delivered => [$e->occurred_at, 'done'],
                $c === C::Failed && $p->kind === 'attempt' => [$e->occurred_at, 'attempt'],
                $c === C::Lost => [$e->occurred_at, 'lost'],
                in_array($c, [C::Cancelled, C::Returning, C::Returned], true) => [$e->occurred_at, 'void'],
                default => [null, null],
            };
        }

        $due = $start ? $clock->add($start, $p->hours * 60 + $minutes) : null;
        // A hold that began after the due time stops nothing any more.
        $over = $due !== null && $how !== 'void' && ($how === 'lost' || ($ended ?? $held ?? now())->greaterThan($due));

        return [
            'started_at' => $start, 'due_at' => $due, 'held_at' => $ended ? null : $held, 'held_minutes' => $minutes, 'ended_at' => $ended, 'breached_at' => $over ? ($p->breached_at ?? now()) : null,
            'state' => match (true) {
                $how === 'void' => 'void',
                $ended !== null => $over ? 'missed' : 'met',
                $start === null => 'waiting',
                default => $held ? 'held' : 'running',
            },
        ];
    }

    /** Whole days, without those on which the company does not work. */
    private function clock(bool $skip): WorkingTime
    {
        $hours = $skip ? SupportSettings::query()->first()?->working_hours : null;
        $closed = $skip ? ClosedDay::query()->where('day', '>=', now()->subYear()->toDateString())->get()->map(fn (ClosedDay $d) => $d->day->toDateString())->values()->all() : [];

        return new WorkingTime($this->context->tenantOrFail()->timezone, $hours === null ? null : array_map(fn (?array $h) => $h ? ['00:00', '24:00'] : null, $hours), $closed);
    }
}
