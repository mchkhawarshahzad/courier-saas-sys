<?php

namespace App\Modules\Dispatch\Http;

use App\Modules\Dispatch\Dispatcher;
use App\Modules\Dispatch\Geo;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Riders\Models\Rider;
use App\Modules\Riders\RiderManager;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** What a rider sees on a phone: the shift, today's runs and earlier ones. */
class RiderAreaController
{
    public function __construct(private readonly RiderManager $riders, private readonly TenantContext $context) {}

    public function today(Request $request, Dispatcher $dispatcher): View
    {
        $rider = $this->rider($request);
        $runs = $rider->runs()->reorder('date')->orderBy('id')->where('status', '!=', 'finished')->with('stops')->get();

        return view('rider.today', [
            'rider' => $rider, 'today' => now($this->context->tenantOrFail()->timezone)->toDateString(), 'runs' => $runs, 'carried' => $runs->mapWithKeys(fn (Run $r) => [$r->id => $dispatcher->carried($r->setRelation('rider', $rider))->count()]),
            'next' => $rider->shifts()->whereNull('checked_in_at')->where('ends_at', '>', now())->first(),
        ]);
    }

    public function history(Request $request): View
    {
        return view('rider.history', [
            'runs' => $this->rider($request)->runs()->reorder()->where('status', 'finished')->withCount(['stops as total' => fn ($q) => $q->where('status', '!=', 'dropped'), 'stops as done' => fn ($q) => $q->where('status', 'done')])->orderByDesc('date')->orderByDesc('id')->simplePaginate(20),
        ]);
    }

    public function duty(Request $request): RedirectResponse
    {
        $rider = $this->rider($request);
        $data = $request->validate(['to' => ['required', Rule::in(['in', 'out', 'break', 'back'])], ...Geo::rules()]);
        RiderManager::seen($rider, Geo::position($data));

        match ($data['to']) {
            'in' => $this->riders->checkIn($rider),
            'out' => $this->riders->checkOut($rider),
            'break' => $this->riders->setBreak($rider, true),
            default => $this->riders->setBreak($rider, false),
        };

        return back()->with('status', __(['in' => 'Shift started.', 'out' => 'Shift ended.', 'break' => 'Enjoy your break.', 'back' => 'Welcome back.'][$data['to']]));
    }

    /** Sent by the page while it is open during a run, so the branch sees where the rider is. */
    public function position(Request $request): Response
    {
        $rider = $this->rider($request);
        $position = Geo::position($request->validate(Geo::rules()));

        // Off duty, nobody is followed.
        if ($position && $rider->duty()->exists()) {
            RiderManager::seen($rider, $position);
        }

        return response()->noContent();
    }

    private function rider(Request $request): Rider
    {
        return Rider::query()->with(['user.roles', 'branch', 'vehicle', 'duty'])->where('user_id', $request->user()->id)->firstOrFail();
    }
}
