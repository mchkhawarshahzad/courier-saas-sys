<?php

namespace App\Modules\Carriers\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\CarrierError;
use App\Modules\Carriers\CarrierProgress;
use App\Modules\Carriers\Handovers;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Carriers\Models\CarrierPickup;
use App\Modules\Carriers\Models\CarrierShipment;
use App\Modules\Pricing\PriceBook;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\Files\TenantStorage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Parcels in the hands of other carriers. */
class HandoverController
{
    /** What needs a person first. */
    private const VIEWS = ['open' => 'Open', 'attention' => 'Needs attention', 'waiting' => 'Not collected yet', 'finished' => 'Finished'];

    public function __construct(private readonly Handovers $handovers, private readonly BranchAccess $access) {}

    public function index(Request $request): View
    {
        $f = $request->validate(['view' => ['nullable', Rule::in(array_keys(self::VIEWS))], 'account' => ['nullable', 'string', 'size:26'], 'q' => ['nullable', 'string', 'max:60']]);
        $view = $f['view'] ?? 'open';
        $rows = CarrierShipment::query()->with('shipment', 'account', 'branch')->whereHas('shipment', fn ($q) => $q->visibleTo($request->user()))
            ->when($f['account'] ?? null, fn ($q, $id) => $q->whereHas('account', fn ($q) => $q->where('ulid', $id)))
            ->when($f['q'] ?? null, fn ($q, $text) => $q->where(fn ($q) => $q->where('number', $text)->orWhereHas('shipment', fn ($q) => $q->where('tracking_no', $text))));
        match ($view) {
            'attention' => $rows->where(fn ($q) => $q->where('state', 'unsure')->orWhere(fn ($q) => $q->where('state', 'booked')->whereNotNull('problem'))),
            'waiting' => $rows->where('state', 'booked')->whereNull('left_at'),
            'finished' => $rows->whereNotIn('state', CarrierShipment::OPEN),
            default => $rows->whereIn('state', CarrierShipment::OPEN),
        };

        return view('tenant.carriers.parcels', ['rows' => $rows->orderByDesc('id')->paginate(30)->withQueryString(), 'view' => $view, 'views' => self::VIEWS, 'filters' => $f, 'accounts' => CarrierAccount::query()->orderBy('name')->pluck('name', 'ulid')]);
    }

    /** Prices are asked for one account at a time by the page, so a slow carrier does not hold up the others. */
    public function create(Request $request, Shipment $shipment): View|RedirectResponse
    {
        $this->authorizeSight($request, $shipment);

        if ($why = $this->handovers->obstacle($shipment, $request->user())) {
            return redirect()->route('tenant.shipments.show', $shipment)->with('error', $why);
        }

        $accounts = CarrierAccount::query()->where('is_active', true)->orderBy('name')->get();

        return view('tenant.carriers.compare', ['s' => $shipment, 'asked' => $accounts->filter(fn ($a) => $a->can('rates') && $a->can('booking')), 'byHand' => $accounts->reject(fn ($a) => $a->can('booking')), 'currencies' => app(PriceBook::class)->currencies(), 'unlinked' => $accounts->whereNull('partner_id')->isNotEmpty() && ! $shipment->dueOnDelivery()->isZero()]);
    }

    public function rates(Request $request, Shipment $shipment, CarrierAccount $account, PriceBook $book): View
    {
        $this->authorizeSight($request, $shipment);
        abort_unless($account->is_active && $account->can('rates'), 404);
        $error = null;
        $rates = [];

        try {
            foreach ($account->adapter()->rates($account, $this->handovers->parcel($shipment)) as $r) {
                try {
                    $sort = (string) BigDecimal::of($r['total'])->multipliedBy($book->factor($r['currency'], $shipment->currency))->toScale(4, RoundingMode::HalfUp);
                } catch (DomainRuleViolation) {
                    // Without an exchange rate it is shown, but cannot be put in order.
                    $sort = null;
                }

                // What the carrier offered is what gets booked, so the page cannot change it.
                $rates[] = [...$r, 'sort' => $sort, 'offer' => Crypt::encrypt(['shipment' => $shipment->id, 'account' => $account->id, 'service' => $r['service'], 'service_name' => $r['name'], 'price' => $r['total'], 'currency' => $r['currency'], 'until' => now()->addMinutes(30)->getTimestamp()])];
            }
        } catch (CarrierError $e) {
            $error = $e->getMessage();
        }

        return view('tenant.carriers._rates', ['s' => $shipment, 'a' => $account, 'rates' => $rates, 'error' => $error]);
    }

    public function store(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->authorizeSight($request, $shipment);

        if ($request->filled('offer')) {
            try {
                $offer = Crypt::decrypt((string) $request->string('offer'));
            } catch (DecryptException) {
                $offer = [];
            }

            if (($offer['shipment'] ?? null) !== $shipment->id || $offer['until'] < now()->getTimestamp()) {
                throw new DomainRuleViolation(__('This price is no longer valid. Load the page again.'));
            }

            $account = CarrierAccount::query()->findOrFail($offer['account']);
            $data = $offer;
        } else {
            $data = $request->validate(['account' => ['required', 'string', 'size:26'], 'number' => ['required', 'string', 'max:60'], 'service_name' => ['nullable', 'string', 'max:120'], 'price' => ['nullable', 'decimal:0,4', 'gte:0', 'lt:1000000000'], 'currency' => ['required', Rule::in(app(PriceBook::class)->currencies())]], [], ['number' => __('their number')]);
            $account = CarrierAccount::query()->where('ulid', $data['account'])->firstOrFail();
        }

        $handover = $this->handovers->book($request->user(), $shipment, $account, $data);

        return redirect()->route('tenant.shipments.show', $shipment)->with(...match ($handover->state) {
            'booked' => ['status', __('Booked with :name under :number.', ['name' => $account->name, 'number' => $handover->number])],
            'failed' => ['error', __(':name refused it: :reason', ['name' => $account->name, 'reason' => $handover->problem])],
            default => ['error', __(':name did not answer clearly. It may be booked there: see below.', ['name' => $account->name])],
        });
    }

    public function again(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        $h = $this->handovers->again($handover);

        return $h->state === 'booked' ? back()->with('status', __('Booked with :name under :number.', ['name' => $h->account->name, 'number' => $h->number])) : back()->with('error', $h->problem);
    }

    public function found(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        $data = $request->validate(['booked' => ['required', 'boolean'], 'number' => ['nullable', 'required_if:booked,1', 'string', 'max:60']], ['number.required_if' => __('Enter the number the company gave you.')]);
        $this->handovers->found($request->user(), $handover, $data['booked'] ? $data['number'] : null);

        return back()->with('status', __('Saved.'));
    }

    public function label(Request $request, Shipment $shipment, CarrierShipment $handover, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        abort_unless($handover->number !== null && ($handover->label_file_id !== null || $handover->account->can('label')), 404);

        return $storage->response($this->handovers->label($handover));
    }

    public function leave(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        abort_unless($handover->state === 'booked' && $handover->left_at === null, 404);
        $this->handovers->leave($request->user(), $handover);

        return back()->with('status', __('Recorded. The parcel is with :name now.', ['name' => $handover->account->name]));
    }

    public function typed(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        $zone = $request->user()->tenant->timezone;
        $data = $request->validate(['group' => ['required', Rule::in(array_keys(CarrierProgress::GROUPS))], 'at' => ['required', 'date_format:Y-m-d\TH:i'], 'place' => ['nullable', 'string', 'max:120'], 'recipient' => ['nullable', 'required_if:group,delivered', 'string', 'max:120'], 'words' => ['nullable', 'string', 'max:160']], ['recipient.required_if' => __('Enter the name of the person who received the parcel.')], ['at' => __('time'), 'group' => __('status')]);
        $at = Carbon::createFromFormat('Y-m-d\TH:i', $data['at'], $zone);

        if ($at->isFuture()) {
            throw new DomainRuleViolation(__('That time has not come yet.'));
        }

        $this->handovers->typed($request->user(), $handover, $data['group'], $data['words'] ?? CarrierProgress::GROUPS[$data['group']][1], $at->toIso8601String(), $data['place'] ?? null, $data['recipient'] ?? null);

        return back()->with('status', __('Recorded.'));
    }

    public function sync(Request $request, Shipment $shipment, CarrierShipment $handover, CarrierProgress $progress): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        abort_unless($handover->state === 'booked' && $handover->account->can('tracking'), 404);
        $h = $progress->sync($handover);

        return $h->problem === null ? back()->with('status', __('This is what :name knows now.', ['name' => $h->account->name])) : back()->with('error', $h->problem);
    }

    public function cancel(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        $this->handovers->cancel($request->user(), $handover, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']);

        return back()->with('status', $handover->refresh()->state === 'cancelled' ? __('Cancelled. The parcel is free again.') : __('Asked. The carrier decides, and its answer appears here.'));
    }

    public function end(Request $request, Shipment $shipment, CarrierShipment $handover): RedirectResponse
    {
        $this->authorizeSight($request, $shipment, $handover);
        $this->handovers->end($request->user(), $handover, $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']);

        return back()->with('status', __('Taken back. Record its next step yourself.'));
    }

    public function pickups(Request $request): View
    {
        $places = $this->access->workplaces($request->user());

        return view('tenant.carriers.pickups', [
            'rows' => CarrierPickup::query()->with('account', 'branch')->whereIn('branch_id', $places->pluck('id'))->orderByDesc('id')->paginate(30), 'accounts' => CarrierAccount::query()->where('is_active', true)->orderBy('name')->get()->filter(fn ($a) => $a->can('pickup')), 'places' => $places,
            'waiting' => CarrierShipment::query()->where('state', 'booked')->whereNull('left_at')->whereIn('branch_id', $places->pluck('id'))->with('account', 'branch')->groupBy('account_id', 'branch_id')->selectRaw('account_id, branch_id, COUNT(*) as n')->get(), 'operation' => (string) Str::uuid(),
            'today' => now($request->user()->tenant->timezone)->toDateString(),
        ]);
    }

    public function pickup(Request $request): RedirectResponse
    {
        $data = $request->validate(['account' => ['required', 'string', 'size:26'], 'branch' => ['required', 'string', 'size:26'], 'day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now($request->user()->tenant->timezone)->toDateString()], 'parcels' => ['required', 'integer', 'between:1,5000'], 'operation_id' => ['required', 'uuid']]);
        $branch = $this->access->workplaces($request->user())->firstWhere('ulid', $data['branch']);
        abort_unless($branch instanceof Branch, 404);
        $pickup = $this->handovers->pickup($request->user(), CarrierAccount::query()->where('ulid', $data['account'])->firstOrFail(), $branch, $data['day'], (int) $data['parcels'], $data['operation_id']);

        return $pickup->state === 'asked' ? back()->with('status', __('The pickup is ordered.')) : back()->with('error', $pickup->answer);
    }

    private function authorizeSight(Request $request, Shipment $shipment, ?CarrierShipment $handover = null): void
    {
        abort_unless(Shipment::query()->visibleTo($request->user())->whereKey($shipment->id)->exists() && ($handover === null || $handover->shipment_id === $shipment->id), 404);
    }
}
