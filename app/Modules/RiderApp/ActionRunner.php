<?php

namespace App\Modules\RiderApp;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\LocalTime;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Geo;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\ProofOfDelivery;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\RunWork;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentPiece;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;

/** Does what an action of the app says, with the same classes the web pages use. A step already done is not a mistake here. */
class ActionRunner
{
    public function __construct(private readonly Dispatcher $dispatcher, private readonly RunWork $work, private readonly RiderManager $riders, private readonly Uploads $uploads) {}

    /**
     * @param  array<string, mixed>  $data
     * @return bool false when a file it names has not arrived
     */
    public function run(Rider $rider, string $uuid, string $kind, array $data): bool
    {
        $data = Validator::make($data, $this->rules($kind))->validate();
        $rider = Rider::query()->with('user', 'branch')->findOrFail($rider->id);
        $position = Geo::position($data);

        if ($kind === 'stop.deliver') {
            return $this->deliver($rider, $uuid, $data, $position);
        }

        match ($kind) {
            'duty.in' => $this->riders->checkIn($rider),
            'duty.out' => $this->riders->checkOut($rider),
            'break.start' => $this->riders->setBreak($rider, true),
            'break.end' => $this->riders->setBreak($rider, false),
            'run.load' => $this->load($rider, $this->openRun($rider, $data['run']), $data['code']),
            'run.start' => $this->start($rider, $this->openRun($rider, $data['run']), $data['stops']),
            'run.finish' => $this->dispatcher->finish($rider->user, $this->openRun($rider, $data['run'])),
            'stop.collect' => $this->collect($rider, $this->stop($rider, $data['stop']), $data['code'], $position),
            'stop.collect_unbooked' => $this->work->collectUnbooked($rider->user, $this->stop($rider, $data['stop']), (int) $data['parcels'], ['operation_id' => $uuid, 'note' => $data['note'] ?? null, 'position' => $position]),
            'stop.fail' => $this->work->fail($rider->user, $this->stop($rider, $data['stop']), ['operation_id' => $uuid, 'reason' => $data['reason'], 'note' => $data['note'] ?? null, 'wanted_date' => $data['wanted_date'] ?? null, 'wanted_window' => $data['wanted_window'] ?? null, 'position' => $position]),
            default => throw new LogicException("Unknown action [{$kind}]."),
        };

        if (! str_starts_with($kind, 'stop.')) {
            RiderManager::seen($rider->refresh(), $position);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{0: string, 1: string}|null  $position
     */
    private function deliver(Rider $rider, string $uuid, array $data, ?array $position): bool
    {
        $stop = $this->stop($rider, $data['stop'])->load('shipment');
        $wanted = array_filter(['signature' => $data['signature'] ?? null, 'photo' => $data['photo'] ?? null]);
        // Sent again after the delivery was saved but its answer was lost: nothing is left to do.
        $done = DeliveryAttempt::query()->where('operation_id', $uuid)->where('run_stop_id', $stop->id)->exists();
        $files = $done ? [] : $this->uploads->find($rider, $wanted);

        if ($files === null) {
            return false;
        }

        $this->work->deliver($rider->user, $stop, [
            'operation_id' => $uuid, 'recipient' => $data['recipient'], 'relation' => $data['relation'] ?? null, ...$files, 'code' => ($data['code'] ?? '') ?: null,
            'collected' => $data['collected'] ?? null, 'note' => $data['note'] ?? null, 'position' => $position, 'pieces' => $data['pieces'] ?? null,
        ]);
        $this->uploads->used($rider, $wanted);

        return true;
    }

    private function load(Rider $rider, Run $run, string $code): void
    {
        if (! $this->known($rider, $code, $run, false)) {
            $this->work->load($rider->user, $run, $code);
        }
    }

    /** @param  array{0: string, 1: string}|null  $position */
    private function collect(Rider $rider, RunStop $stop, string $code, ?array $position): void
    {
        if (! $this->known($rider, $code, $stop->run, true)) {
            $this->work->collect($rider->user, $stop, $code, $position);
        }
    }

    /** @param  list<string>  $known */
    private function start(Rider $rider, Run $run, array $known): void
    {
        if ($run->status === 'planned') {
            $this->dispatcher->start($rider->user, $run, $known);
        }
    }

    /** Whether this scan has been worked in before: the rider has the piece, or its stop already has a result. */
    private function known(Rider $rider, string $code, Run $run, bool $pickup): bool
    {
        $piece = ShipmentPiece::scan($code);
        $stops = RunStop::query()->where('run_id', $run->id)->where('shipment_id', $piece->shipment_id)->where('kind', $pickup ? '=' : '!=', 'pickup')->whereIn('status', ['assigned', 'loaded', 'done', 'failed'])->pluck('status');

        return $stops->isNotEmpty() && (($piece->holder_type === 'person' && (int) $piece->holder_id === $rider->user_id) || $stops->intersect(['assigned', 'loaded'])->isEmpty());
    }

    private function openRun(Rider $rider, string $ulid): Run
    {
        return Run::query()->with('rider.user', 'branch')->where('rider_id', $rider->id)->where('ulid', $ulid)->first() ?? throw new DomainRuleViolation(__('This run is not yours.'));
    }

    private function stop(Rider $rider, string $ulid): RunStop
    {
        return RunStop::query()->with('run.rider.user', 'run.branch')->whereHas('run', fn ($q) => $q->where('rider_id', $rider->id))->where('ulid', $ulid)->first() ?? throw new DomainRuleViolation(__('This run is not yours.'));
    }

    /** @return array<string, mixed> */
    private function rules(string $kind): array
    {
        $stop = ['stop' => ['required', 'string', 'size:26'], ...Geo::rules()];
        $note = ['note' => ['nullable', 'string', 'max:500']];

        return match ($kind) {
            'run.load' => ['run' => ['required', 'string', 'size:26'], 'code' => ['required', 'string', 'max:60'], ...Geo::rules()],
            'run.start' => ['run' => ['required', 'string', 'size:26'], 'stops' => ['present', 'array', 'max:500'], 'stops.*' => ['string', 'size:26'], ...Geo::rules()],
            'run.finish' => ['run' => ['required', 'string', 'size:26'], ...Geo::rules()],
            'stop.collect' => [...$stop, 'code' => ['required', 'string', 'max:60']],
            'stop.collect_unbooked' => [...$stop, ...$note, 'parcels' => ['required', 'integer', 'between:1,1000']],
            'stop.deliver' => [...$stop, ...$note, 'recipient' => ['required', 'string', 'max:120'], 'relation' => ['nullable', Rule::in(array_keys(ProofOfDelivery::RELATIONS))], 'signature' => ['nullable', 'uuid'], 'photo' => ['nullable', 'uuid'],
                'code' => ['nullable', 'string', 'max:12'], 'collected' => ['nullable', 'decimal:0,4', 'min:0'], 'pieces' => ['nullable', 'array', 'max:500'], 'pieces.*' => ['string', 'max:60']],
            'stop.fail' => [...$stop, 'note' => ['nullable', 'string', 'max:300'], 'reason' => ['required', 'string', 'max:30'], 'wanted_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now(LocalTime::timezone())->subDays(7)->toDateString()], 'wanted_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)]],
            default => Geo::rules(),
        };
    }
}
