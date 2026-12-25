<?php

namespace App\Modules\RiderApp;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Moment;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\OperationsChanged;
use App\Modules\Identity\Models\User;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Takes in what phones did, also hours later. Each action has a UUID and counts once;
 * one that no longer fits is kept for staff, never dropped.
 */
class ActionInbox
{
    /** An action that breaks the server this often must not hold up all that follow it. */
    private const FAILURES = 5;

    public function __construct(private readonly ActionRunner $runner, private readonly TenantContext $context, private readonly RiderPush $push) {}

    /**
     * @param  Carbon  $clock  the phone's own time when it sent this
     * @param  bool  $attended  the rider is looking at the form and can put a mistake right, so a refusal is not kept
     * @param  list<array{uuid: string, kind: string, at: string, data: array<string, mixed>}>  $actions
     * @return list<array{uuid: string, status: string, message: ?string}>
     */
    public function receive(Rider $rider, RiderDevice $device, Carbon $clock, bool $attended, array $actions): array
    {
        return $this->oneAtATime($rider, function () use ($rider, $device, $clock, $attended, $actions) {
            $skew = $clock->diffInSeconds(now(), false);
            $results = [];

            foreach ($actions as $action) {
                $uuid = strtolower($action['uuid']);

                if ($known = RiderAction::query()->where('uuid', $uuid)->first()) {
                    $results[] = $known->rider_id === $rider->id ? $this->answer($known) : ['uuid' => $uuid, 'status' => 'refused', 'message' => __('This action belongs to another rider.')];

                    continue;
                }

                $at = $this->moment($rider, Carbon::parse($action['at'])->utc()->addSeconds((int) $skew), $action['data']);

                try {
                    $status = Moment::at($at, fn () => $this->runner->run($rider, $uuid, $action['kind'], $action['data'])) ? 'done' : 'missing';
                    $message = null;
                } catch (DomainRuleViolation|ValidationException $e) {
                    [$status, $message] = ['refused', $e->getMessage()];
                } catch (Throwable $e) {
                    report($e);
                    $key = "rider-action:{$this->context->idOrFail()}:{$uuid}";
                    Cache::add($key, 0, now()->addDay());

                    if (Cache::increment($key) < self::FAILURES) {
                        // What comes after it may depend on it, so the phone sends the rest again.
                        $results[] = ['uuid' => $uuid, 'status' => 'error', 'message' => __('The server had a problem. The app tries again.')];

                        break;
                    }

                    [$status, $message] = ['refused', __('The server could not record this.')];
                }

                if ($status === 'missing' || ($status === 'refused' && $attended)) {
                    $results[] = ['uuid' => $uuid, 'status' => $status, 'message' => $message];

                    continue;
                }

                $results[] = $this->answer(RiderAction::create([
                    'uuid' => $uuid, 'rider_id' => $rider->id, 'rider_device_id' => $device->id, 'kind' => $action['kind'], ...$this->subject($action['data']),
                    'payload' => $action['data'], 'happened_at' => $at, 'received_at' => now(), 'status' => $status, 'message' => $message ? mb_substr($message, 0, 500) : null,
                ]));

                if ($status === 'refused') {
                    OperationsChanged::announce('runs');
                }
            }

            return $results;
        });
    }

    /** Staff have put right what stood in the way. */
    public function retry(User $actor, RiderAction $action): void
    {
        $this->oneAtATime($action->rider, function () use ($actor, $action) {
            $action->refresh();

            if ($action->status !== 'refused') {
                throw new DomainRuleViolation(__('This has already been settled.'));
            }

            try {
                if (! Moment::at($action->happened_at, fn () => $this->runner->run($action->rider, $action->uuid, $action->kind, $action->payload))) {
                    throw new DomainRuleViolation(__('A file of this delivery is missing.'));
                }
            } catch (DomainRuleViolation|ValidationException $e) {
                $action->update(['message' => mb_substr($e->getMessage(), 0, 500)]);

                throw new DomainRuleViolation($e->getMessage());
            }

            $action->update(['status' => 'done', 'message' => null, 'settled_by' => $actor->id, 'settled_at' => now()]);
            $this->push->changed([$action->rider->user_id]);
        });
    }

    public function settle(User $actor, RiderAction $action, string $note): void
    {
        $changed = RiderAction::query()->whereKey($action->id)->where('status', 'refused')->update(['status' => 'settled', 'settled_by' => $actor->id, 'settled_at' => now(), 'settled_note' => $note]);

        if ($changed === 0) {
            throw new DomainRuleViolation(__('This has already been settled.'));
        }

        $this->push->changed([$action->rider->user_id]);
    }

    /** @return array{uuid: string, status: string, message: ?string} */
    private function answer(RiderAction $action): array
    {
        return ['uuid' => $action->uuid, 'status' => $action->status === 'done' ? 'done' : 'refused', 'message' => $action->message];
    }

    /**
     * Never in the future, and never before what the same rider did last or what happened to this parcel last.
     *
     * @param  array<string, mixed>  $data
     */
    private function moment(Rider $rider, Carbon $at, array $data): Carbon
    {
        $before = array_filter([
            RiderAction::query()->where('rider_id', $rider->id)->where('status', 'done')->latest('id')->first()?->happened_at,
            is_string($data['stop'] ?? null) ? RunStop::query()->with('shipment')->where('ulid', $data['stop'])->first()?->shipment?->status_changed_at : null,
        ]);

        foreach ($before as $earlier) {
            $at = $at->max($earlier);
        }

        return $at->min(now())->copy();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{run_id: ?int, run_stop_id: ?int}
     */
    private function subject(array $data): array
    {
        $stop = is_string($data['stop'] ?? null) ? RunStop::query()->where('ulid', $data['stop'])->first() : null;
        $run = $stop === null && is_string($data['run'] ?? null) ? Run::query()->where('ulid', $data['run'])->value('id') : $stop?->run_id;

        return ['run_id' => $run, 'run_stop_id' => $stop?->id];
    }

    /**
     * A phone that lost the answer sends its batch again while the first is still at work. The second waits, and then finds each result.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function oneAtATime(Rider $rider, Closure $work): mixed
    {
        $name = substr(sha1(DB::getDatabaseName()), 0, 10).":rider:{$rider->id}";
        abort_unless((int) DB::scalar('SELECT GET_LOCK(?, 25)', [$name]) === 1, 503, __('The server is busy. The app tries again.'));

        try {
            return $work();
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
