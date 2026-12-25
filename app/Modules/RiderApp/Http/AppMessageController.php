<?php

namespace App\Modules\RiderApp\Http;

use App\Core\Support\LocalTime;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\RiderApp\ActionInbox;
use App\Modules\RiderApp\Devices;
use App\Modules\RiderApp\Models\RiderAction;
use App\Modules\RiderApp\Models\RiderDevice;
use App\Modules\RiderApp\Models\RiderLocation;
use App\Modules\RiderApp\Models\RiderUpload;
use App\Modules\RiderApp\Track;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** For staff: what phones sent that could not be recorded, phones that are signed in, and the way of a rider. */
class AppMessageController
{
    public function index(Request $request): View
    {
        $view = $request->validate(['view' => ['nullable', 'in:open,settled']])['view'] ?? 'open';

        return view('tenant.app-messages.index', [
            'view' => $view, 'messages' => RiderAction::query()->visibleTo($request->user())->with(['rider.user', 'run', 'stop.shipment', 'stop.request.address', 'settler'])
                ->when($view === 'open', fn ($q) => $q->where('status', 'refused')->orderBy('id'), fn ($q) => $q->whereNotNull('settled_at')->orderByDesc('settled_at'))->simplePaginate(25)->withQueryString(),
            'open' => RiderAction::query()->visibleTo($request->user())->where('status', 'refused')->count(),
        ]);
    }

    public function file(RiderAction $message, string $kind, TenantStorage $storage): StreamedResponse
    {
        $upload = RiderUpload::query()->with('file')->where('rider_id', $message->rider_id)->where('uuid', $message->payload[$kind] ?? '')->firstOrFail();

        return $storage->response($upload->file);
    }

    public function retry(Request $request, RiderAction $message, ActionInbox $inbox): RedirectResponse
    {
        $inbox->retry($request->user(), $message->load('rider'));

        return back()->with('status', __('Recorded, with the time it happened.'));
    }

    public function settle(Request $request, RiderAction $message, ActionInbox $inbox): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $inbox->settle($request->user(), $message->load('rider'), $data['note']);

        return back()->with('status', __('Settled. The rider sees your note.'));
    }

    public function way(Request $request, Rider $rider): View
    {
        $zone = LocalTime::timezone();
        $today = now($zone)->startOfDay();
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()]])['date'] ?? $today->toDateString();
        $from = Carbon::parse($date, $zone)->startOfDay()->utc();
        $until = Carbon::parse($date, $zone)->endOfDay()->utc();
        $points = RiderLocation::query()->where('rider_id', $rider->id)->whereBetween('recorded_at', [$from, $until])->orderBy('recorded_at')->toBase()->get(['latitude', 'longitude', 'recorded_at']);
        $stops = RunStop::query()->with('shipment', 'request.address', 'attempts')->whereHas('run', fn ($q) => $q->where('rider_id', $rider->id))->whereIn('status', ['done', 'failed'])->whereBetween('closed_at', [$from, $until])->orderBy('closed_at')->get();

        return view('tenant.riders.way', [
            'rider' => $rider->load('user', 'branch'), 'date' => $date, 'today' => $today->toDateString(), 'earliest' => $today->copy()->subDays(Track::KEEP_DAYS)->toDateString(), 'stops' => $stops, 'tiles' => config('platform.map_tiles'),
            'points' => $points->map(fn ($p) => [(float) $p->latitude, (float) $p->longitude])->all(), 'span' => $points->isEmpty() ? null : [Carbon::parse($points->first()->recorded_at, 'UTC'), Carbon::parse($points->last()->recorded_at, 'UTC')],
            'places' => $stops->map(function (RunStop $s) {
                $at = $s->attempts->last();

                return $at?->latitude === null ? null : ['at' => [(float) $at->latitude, (float) $at->longitude], 'name' => $s->place()['name'], 'done' => $s->status === 'done'];
            })->filter()->values()->all(),
        ]);
    }

    public function signOut(Rider $rider, string $device, Devices $devices): RedirectResponse
    {
        $devices->signOut($found = RiderDevice::query()->signedIn()->where('user_id', $rider->user_id)->where('ulid', $device)->firstOrFail());

        return back()->with('status', __(':phone is signed out.', ['phone' => $found->name]));
    }
}
