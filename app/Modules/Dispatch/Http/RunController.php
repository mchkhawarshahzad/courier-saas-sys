<?php

namespace App\Modules\Dispatch\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Dispatch\DeliveryCodes;
use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Geo;
use App\Modules\Dispatch\Models\DeliveryAttempt;
use App\Modules\Dispatch\Models\DeliverySettings;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Dispatch\Routes;
use App\Modules\Dispatch\RunWork;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Merchants\Models\ShipmentRequest;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Work on a run. Riders and dispatchers use the same actions; what each may touch is decided by the run itself. */
class RunController
{
    public function __construct(private readonly Dispatcher $dispatcher, private readonly RunWork $work) {}

    /**
     * The actions riders and dispatchers share, under the prefix of their own area.
     *
     * @param  list<string>  $see
     * @param  list<string>  $work
     */
    public static function routes(array $see = [], array $work = []): void
    {
        Route::middleware($see)->group(function () {
            Route::get('/runs/{run}', 'show')->name('runs.show');
            Route::get('/stops/{stop}', 'stop')->name('stops.show');
        });
        Route::middleware($work)->group(function () {
            Route::post('/runs/{run}/start', 'start')->name('runs.start');
            Route::post('/runs/{run}/finish', 'finish')->name('runs.finish');
            Route::post('/runs/{run}/scan', 'scan')->name('runs.scan');
            Route::post('/stops/{stop}/collect', 'collect')->name('stops.collect');
            Route::post('/stops/{stop}/collect-unbooked', 'collectUnbooked')->name('stops.collect-unbooked');
            Route::post('/stops/{stop}/deliver', 'deliver')->name('stops.deliver');
            Route::post('/stops/{stop}/fail', 'fail')->name('stops.fail');
            Route::post('/stops/{stop}/code', 'sendCode')->name('stops.code');
        });
    }

    public function index(Request $request): View
    {
        $filters = array_filter($request->validate(['status' => ['nullable', Rule::in(array_keys(Run::STATES))], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:60']]));

        return view('tenant.runs.index', [
            'filters' => $filters,
            'runs' => Run::query()->visibleTo($request->user())->with(['rider.user', 'branch', 'vehicle'])->withCount(['stops as total' => fn ($q) => $q->where('status', '!=', 'dropped'), 'stops as done' => fn ($q) => $q->where('status', 'done'), 'stops as failed' => fn ($q) => $q->where('status', 'failed')])
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($filters['from'] ?? null, fn ($q, $v) => $q->where('date', '>=', $v))->when($filters['to'] ?? null, fn ($q, $v) => $q->where('date', '<=', $v))
                ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('number', $v)->orWhereHas('rider.user', fn ($q) => $q->where('name', 'like', '%'.addcslashes($v, '%_\\').'%'))))
                ->orderByDesc('date')->orderByDesc('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function show(Request $request, Run $run): View
    {
        $run->load(['rider.user', 'rider.duty', 'branch', 'vehicle', 'stops.shipment.pieces', 'stops.shipment.service', 'stops.request.address', 'stops.request.merchant', 'stops.attempts']);

        $places = $run->stops->filter(fn (RunStop $s) => $s->isOpen() && $s->place()['position'])->map(fn (RunStop $s) => ['at' => $s->place()['position'], 'name' => $s->place()['name'], 'done' => ! $s->willBeLate()])->values()->all();
        $start = $run->branch->latitude === null || $run->status !== 'planned' ? [] : [[(float) $run->branch->latitude, (float) $run->branch->longitude]];

        return view($request->user()->type === UserType::Rider ? 'rider.run' : 'tenant.runs.show', [
            'way' => ['places' => $places, 'points' => [...$start, ...array_column($places, 'at')]],
            'run' => $run, 'load' => $this->dispatcher->load($run), 'carried' => $this->dispatcher->carried($run),
            'open' => $run->stops->filter(fn (RunStop $s) => $s->isOpen())->values(), 'closed' => $run->stops->filter(fn (RunStop $s) => in_array($s->status, ['done', 'failed'], true))->sortByDesc('closed_at')->values(),
        ]);
    }

    public function stop(Request $request, RunStop $stop): View
    {
        $stop->load(['run.rider.user', 'run.branch', 'shipment.pieces', 'shipment.service', 'request.address', 'request.merchant', 'attempts.proof']);

        return view($request->user()->type === UserType::Rider ? 'rider.stop' : 'tenant.runs.stop', ['stop' => $stop, 'operation' => (string) Str::uuid(), 'settings' => DeliverySettings::current()]);
    }

    public function start(Request $request, Run $run): RedirectResponse
    {
        $this->dispatcher->start($request->user(), $run);

        return back()->with('status', __('Run started.'));
    }

    public function finish(Request $request, Run $run): RedirectResponse
    {
        $this->dispatcher->finish($request->user(), $run);

        return back()->with('status', __('Run finished.'));
    }

    public function scan(Request $request, Run $run): JsonResponse|RedirectResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:60']])['code'];
        $stop = $this->work->load($request->user(), $run, $code);
        $left = RunStop::query()->where('run_id', $run->id)->where('kind', '!=', 'pickup')->where('status', 'assigned')->count();

        return $this->scanned($request, $code, $stop->status === 'loaded' ? __(':number is complete.', ['number' => $stop->shipment?->tracking_no]) : __('More pieces of :number to scan.', ['number' => $stop->shipment?->tracking_no]), $left);
    }

    public function collect(Request $request, RunStop $stop): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60'], ...Geo::rules()]);
        $done = $this->work->collect($request->user(), $stop, $data['code'], Geo::position($data));
        $left = RunStop::query()->where('run_id', $stop->run_id)->where('kind', 'pickup')->whereIn('status', ['assigned', 'loaded'])
            ->when($stop->shipment_request_id, fn ($q, $id) => $q->where('shipment_request_id', $id), fn ($q) => $q->whereKey($stop->id))->count();

        return $this->scanned($request, $data['code'], $done->refresh()->status === 'done' ? __(':number is complete.', ['number' => $done->shipment->tracking_no]) : __('More pieces of :number to scan.', ['number' => $done->shipment->tracking_no]), $left);
    }

    public function collectUnbooked(Request $request, RunStop $stop): RedirectResponse
    {
        $data = $request->validate(['parcels' => ['required', 'integer', 'min:1', 'max:1000'], 'note' => ['nullable', 'string', 'max:500'], 'operation_id' => ['required', 'uuid'], ...Geo::rules()]);
        $this->work->collectUnbooked($request->user(), $stop, (int) $data['parcels'], ['operation_id' => $data['operation_id'], 'note' => $data['note'] ?? null, 'position' => Geo::position($data)]);

        return $this->toRun($request, $stop)->with('status', __('Pickup saved.'));
    }

    public function deliver(Request $request, RunStop $stop): RedirectResponse
    {
        $this->work->deliver($request->user(), $stop->load('run.rider.user', 'shipment'), HandOverForm::read($request));

        return $this->toRun($request, $stop)->with('status', $stop->kind === 'return' ? __('Return saved.') : __('Delivery saved.'));
    }

    public function fail(Request $request, RunStop $stop): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(DeliveryAttempt::REASONS[$stop->kind]))], 'note' => ['nullable', 'string', 'max:300'],
            'wanted_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:reason,other_day'], 'wanted_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)], 'operation_id' => ['required', 'uuid'], ...Geo::rules(),
        ], ['reason.required' => __('Choose a reason from the list.'), 'wanted_date.required_if' => __('Choose the day the receiver wants.')]);
        $this->work->fail($request->user(), $stop, [...$data, 'position' => Geo::position($data)]);

        return $this->toRun($request, $stop)->with('status', __('Saved. Bring the parcel back to the branch if you still have it.'));
    }

    public function sendCode(Request $request, RunStop $stop, DeliveryCodes $codes): RedirectResponse
    {
        $this->dispatcher->authorize($request->user(), $stop->run, own: true);

        if ($stop->shipment === null || ! $stop->isOpen() || $stop->run->status !== 'started') {
            throw new DomainRuleViolation(__('This stop already has a result.'));
        }

        return back()->with(...($codes->send($stop->shipment) ? ['status', __('A new code is on its way to the receiver.')] : ['error', __('The receiver cannot be reached by message. Ask your branch to read out a code.')]));
    }

    public function drop(Request $request, RunStop $stop): RedirectResponse
    {
        $this->dispatcher->drop($request->user(), $stop, $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null);

        return back()->with('status', __('Taken off the run.'));
    }

    /** One step up or down, or a full order from dragging. */
    public function reorder(Request $request, Run $run, Routes $routes): RedirectResponse
    {
        $data = $request->validate(['stop' => ['nullable', 'string', 'size:26'], 'by' => ['required_with:stop', Rule::in(['-1', '1'])], 'nearest' => ['nullable', 'boolean']]);
        $this->dispatcher->authorize($request->user(), $run);

        if ($data['nearest'] ?? false) {
            $plan = $routes->plan($run);
            $said = $plan['minutes'] > 0 ? trans_choice('{1} The new order saves about 1 minute of driving.|[2,*] The new order saves about :count minutes of driving.', $plan['minutes']) : __('No shorter order was found than this one.');

            return back()->with('status', $said.($plan['late'] ? ' '.trans_choice('{1} 1 stop cannot be reached in time.|[2,*] :count stops cannot be reached in time.', $plan['late']) : ''));
        }

        $order = $run->stops()->whereIn('status', ['assigned', 'loaded'])->pluck('ulid')->all();
        $at = array_search($data['stop'] ?? '', $order, true);
        $to = $at === false ? null : $at + (int) $data['by'];

        if ($to !== null && isset($order[$to])) {
            [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
            $this->dispatcher->reorder($request->user(), $run, $order);
        }

        return back();
    }

    /** @return Collection<int, ShipmentRequest> accepted pickup requests nobody was sent to yet */
    public static function openPickups(Request $request): Collection
    {
        return ShipmentRequest::query()->visibleTo($request->user())->where('kind', 'pickup')->where('status', 'accepted')->with(['merchant', 'address'])->withCount('shipments')->orderBy('wanted_date')->get()
            ->reject(fn (ShipmentRequest $r) => RunStop::query()->where('shipment_request_id', $r->id)->whereIn('status', ['assigned', 'loaded'])->exists())->values()->toBase();
    }

    private function scanned(Request $request, string $code, string $message, int $left): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['code' => strtoupper(trim($code)), 'message' => $message, 'left' => $left]) : back()->with('status', $message);
    }

    private function toRun(Request $request, RunStop $stop): RedirectResponse
    {
        return redirect()->route($request->user()->type === UserType::Rider ? 'tenant.rider.runs.show' : 'tenant.runs.show', $stop->run);
    }
}
