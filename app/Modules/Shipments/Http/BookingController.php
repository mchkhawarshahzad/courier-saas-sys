<?php

namespace App\Modules\Shipments\Http;

use App\Core\Support\Regions;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\BookingCatalogue;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\CounterDesk;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\ShipmentBooker;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BookingController
{
    public function __construct(private readonly BranchAccess $access, private readonly TenantContext $context) {}

    public function create(Request $request): View
    {
        return $this->form($request, false);
    }

    public function counter(Request $request): View
    {
        return $this->form($request, true);
    }

    /** The price while the form is being filled in. Incomplete input is not an error here. */
    public function quote(Request $request, ShipmentBooker $booker, BookingCatalogue $catalogue): JsonResponse
    {
        $rules = collect(BookingRules::rules())->only(['service', 'cod_amount', 'declared_value', 'discount', 'freight', 'insured', 'pieces', 'pieces.*.weight', 'pieces.*.length', 'pieces.*.width', 'pieces.*.height', 'sender.country', 'receiver.country'])->all();
        $input = $request->validate([...$rules, 'receiver.city' => ['nullable', 'string', 'max:120'], 'receiver.postal_code' => ['nullable', 'string', 'max:20']], BookingRules::messages(), BookingRules::names());
        $quote = $booker->quote($input, $request->user(), $catalogue);

        return response()->json([
            'actual' => $quote->actualWeight, 'volumetric' => $quote->volumetricWeight, 'chargeable' => $quote->chargeableWeight,
            'charges' => array_map(fn ($c) => ['description' => $c['description'], 'amount' => $c['amount']->format()], $quote->charges),
            'total' => $quote->total->format(),
            'branch' => $catalogue->branchFor($input['receiver']['country'], (string) ($input['receiver']['city'] ?? ''), $input['receiver']['postal_code'] ?? null)?->ulid,
        ]);
    }

    public function store(Request $request, ShipmentBooker $booker, CounterDesk $desk): JsonResponse
    {
        $counter = $request->boolean('counter');
        $input = $request->validate([...BookingRules::rules(), 'operation_id' => ['required', 'uuid']], BookingRules::messages(), BookingRules::names());
        /** @var User $user */
        $user = $request->user();
        $shipment = $counter ? $desk->accept($input, $user, $input['operation_id']) : $booker->book($input, $user, 'panel', $input['operation_id']);
        $request->session()->flash('status', __('Booked :number.', ['number' => $shipment->tracking_no]));

        return response()->json(['url' => route('tenant.shipments.show', $shipment)], 201);
    }

    private function form(Request $request, bool $counter): View
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $this->context->tenantOrFail();
        $catalogue = app(BookingCatalogue::class);
        $workplaces = $this->access->workplaces($user);
        $again = $request->query('again') ? Shipment::query()->visibleTo($user)->with('pieces')->where('ulid', $request->query('again'))->first() : null;
        $merchants = Merchant::query()->visibleTo($user)->where('status', 'active')->orderBy('business_name')->limit(1000)->get();

        return view('tenant.shipments.book', [
            'counter' => $counter,
            'ready' => $workplaces->isNotEmpty() && $catalogue->services->isNotEmpty(),
            'hasRates' => $catalogue->rates->isNotEmpty(),
            'props' => [
                'counter' => $counter,
                'operationId' => (string) Str::uuid(),
                'urls' => ['store' => route('tenant.shipments.store'), 'quote' => route('tenant.shipments.quote')],
                'currency' => $tenant->currency,
                'mayPrice' => $user->hasPermission('shipments.price'),
                'countries' => array_map(fn ($code, $name) => ['value' => $code, 'label' => $name], array_keys(Regions::countries()), Regions::countries()),
                'services' => $catalogue->services->map(fn ($s) => ['value' => $s->ulid, 'label' => $s->name.' · '.($s->transit_hours % 24 === 0 ? trans_choice('{1} 1 day|[2,*] :count days', intdiv($s->transit_hours, 24)) : $s->transit_hours.' h'), 'scope' => $s->scope])->values(),
                'categories' => $catalogue->categories->map(fn ($c) => ['value' => $c->ulid, 'label' => $c->name])->values(),
                'origins' => $workplaces->map(fn (Branch $b) => ['value' => $b->ulid, 'label' => $b->title(), 'address' => $b->only(['city', 'country'])])->values(),
                'branches' => $catalogue->branches->map(fn (Branch $b) => ['value' => $b->ulid, 'label' => $b->title()])->values(),
                'merchants' => $merchants->map(fn (Merchant $m) => ['value' => $m->ulid, 'label' => $m->business_name.' · '.$m->code, 'account' => $m->billing_type === 'account', 'sender' => BookingRules::senderFrom($m)])->values(),
                'payments' => Shipment::PAYMENT,
                'windows' => Shipment::PICKUP_WINDOWS,
                'today' => now($tenant->timezone)->toDateString(),
                'initial' => $this->initial($again, $tenant->country, $workplaces->first()),
            ],
        ]);
    }

    /** @return array<string, mixed> an empty form, or a copy of an earlier shipment */
    private function initial(?Shipment $from, string $country, ?Branch $origin): array
    {
        $party = fn (string $p) => collect(array_keys(BookingRules::contact()))->mapWithKeys(fn ($k) => [$k => $from ? $from->getAttribute("{$p}_{$k}") : ($k === 'country' ? $country : null)])->all();

        return [
            'sender' => $party('sender'), 'receiver' => $party('receiver'),
            'merchant' => $from?->merchant?->ulid, 'service' => $from?->service->ulid, 'category' => $from?->parcelCategory?->ulid,
            'origin_branch' => $from ? $from->origin->ulid : $origin?->ulid, 'destination_branch' => $from?->destination?->ulid,
            'payment_method' => $from->payment_method ?? 'sender_cash',
            'pieces' => $from ? $from->pieces->map->only(['weight', 'length', 'width', 'height', 'contents'])->all() : [['weight' => null, 'length' => null, 'width' => null, 'height' => null, 'contents' => null]],
        ];
    }
}
