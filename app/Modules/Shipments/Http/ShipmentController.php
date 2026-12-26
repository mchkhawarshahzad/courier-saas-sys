<?php

namespace App\Modules\Shipments\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\CashCollection;
use App\Modules\Finance\Models\MerchantCharge;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Returns\Returns;
use App\Modules\Riders\Models\Rider;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\Engagements;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\SavedFilter;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentAttachment;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Modules\Shipments\ShipmentEditor;
use App\Modules\Shipments\ShipmentFilters;
use App\Modules\Shipments\StatusMachine;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShipmentController
{
    public const PRINT_LIMIT = 100;

    public const UPDATE_LIMIT = 200;

    private const FILE = ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'];

    public function __construct(
        private readonly StatusMachine $machine,
        private readonly ShipmentEditor $editor,
        private readonly BranchAccess $access,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $filters = ShipmentFilters::from($request);
        $query = ShipmentFilters::query($filters, $user);

        return view('tenant.shipments.index', [
            // Counting stops at ten thousand: past that, nobody needs the exact figure.
            'count' => DB::query()->fromSub((clone $query)->toBase()->select('shipments.id')->limit(10001), 'c')->count(),
            'shipments' => $query->with(['merchant', 'origin', 'destination', 'service'])->orderByDesc('shipments.id')->cursorPaginate(25)->withQueryString(),
            'filters' => $filters,
            'saved' => SavedFilter::query()->where('user_id', $user->id)->where('page', 'shipments')->orderBy('name')->get(),
            'statuses' => $this->machine->statuses(),
            'branches' => Branch::query()->visibleTo($user)->orderBy('name')->get(),
            'services' => ServiceType::query()->orderBy('name')->get(),
            'riders' => $user->hasPermission('riders.view') ? Rider::query()->visibleTo($user)->with('user')->get()->pluck('user.name', 'ulid')->sort() : collect(),
            'merchants' => $user->hasPermission('merchants.view') ? Merchant::query()->visibleTo($user)->orderBy('business_name')->limit(1000)->get() : collect(),
        ]);
    }

    public function show(Request $request, Shipment $shipment): View
    {
        /** @var User $user */
        $user = $request->user();
        $shipment->load(['merchant', 'service', 'parcelCategory', 'origin', 'destination', 'location', 'bookedBy', 'pieces', 'charges', 'events.branch', 'events.attachments.file', 'attachments.file', 'attachments.user', 'parent', 'children', 'openStop.run.rider.user', 'proofs' => fn ($q) => $q->whereNull('voided_at'), 'returns', 'custody' => fn ($q) => $q->with('piece')]);
        // On a run, a manifest or in a bag, its next step is recorded there.
        $engaged = Engagements::of($shipment);
        $choices = $engaged ? collect() : $this->machine->choices($shipment, $user);

        return view('tenant.shipments.show', [
            'shipment' => $shipment,
            'statuses' => $this->machine->statuses(),
            'engaged' => $engaged,
            'choices' => $choices->reject(fn ($s) => $s->category->isHandOver()), 'handOver' => $choices->contains(fn ($s) => $s->category->isHandOver()),
            'returnKinds' => $user->hasPermission('returns.create') ? app(Returns::class)->possible($shipment) : [],
            'workplaces' => $this->access->workplaces($user),
            'operation' => (string) Str::uuid(), 'money' => $this->money($shipment, $user),
        ]);
    }

    /** @return list<array<string, mixed>> cash taken and charges, each with where it stands now */
    private function money(Shipment $shipment, User $user): array
    {
        $rows = CashCollection::query()->with('settled.settlement')->where('shipment_id', $shipment->id)->orderBy('id')->get()->toBase()->map(fn (CashCollection $c) => [
            'text' => ['sender' => 'Paid by the sender', 'return' => 'Paid at the return'][$c->kind] ?? 'Collected at delivery', 'at' => $c->collected_at, 'amount' => $c->money('amount'), 'state' => CashCollection::STATES[$c->state],
            'link' => $c->settled && $user->hasPermission('settlements.view') ? [$c->settled->settlement->number, route('tenant.settlements.show', $c->settled->settlement)] : null,
        ]);

        return [...$rows->all(), ...MerchantCharge::query()->with('invoice')->where('shipment_id', $shipment->id)->orderBy('id')->get()->toBase()->map(fn (MerchantCharge $c) => [
            'text' => $c->kind === 'return' ? 'Return charged to the merchant' : 'Charged to the merchant', 'at' => $c->created_at, 'amount' => $c->money('amount'), 'state' => $c->is_reversed ? ['Taken back', 'mute'] : ($c->invoice ? ['Invoiced', 'good'] : ['Not invoiced', 'info']),
            'link' => $c->invoice && $user->hasPermission('invoices.view') ? [$c->invoice->number, route('tenant.invoices.show', $c->invoice)] : null,
        ])->all()];
    }

    public function edit(Shipment $shipment): View
    {
        return view('tenant.shipments.edit', [
            'shipment' => $shipment, 'countries' => Regions::countries(),
            'branches' => Branch::query()->where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn (Branch $b) => [$b->ulid => $b->title()]),
        ]);
    }

    public function update(Request $request, Shipment $shipment, TenantContext $context): RedirectResponse
    {
        $rules = [
            'order_ref' => ['nullable', 'string', 'max:80'], 'instructions' => ['nullable', 'string', 'max:500'],
            'destination_branch' => ['nullable', 'string', 'size:26'], 'expected_delivery_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'pickup_date' => ['nullable', 'date_format:Y-m-d'], 'pickup_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'], 'delivery_window' => ['nullable', Rule::in(Shipment::PICKUP_WINDOWS)], 'is_priority' => ['nullable', 'boolean'],
            'receiver_latitude' => ['nullable', 'required_with:receiver_longitude', 'numeric', 'between:-90,90'], 'receiver_longitude' => ['nullable', 'required_with:receiver_latitude', 'numeric', 'between:-180,180'],
        ];

        foreach (['sender', 'receiver'] as $party) {
            // The country sets the price, so it stays as booked.
            foreach (collect(BookingRules::contact())->except('country') as $key => $rule) {
                $rules["{$party}_{$key}"] = $rule;
            }
        }

        $data = $request->validate($rules, ['regex' => __('The :attribute is not valid.')]);
        $branch = ($data['destination_branch'] ?? null) ? Branch::query()->where('is_active', true)->where('ulid', $data['destination_branch'])->firstOrFail() : null;
        $expected = ($data['expected_delivery_at'] ?? null) ? now()->createFromFormat('Y-m-d\TH:i', $data['expected_delivery_at'], $context->tenantOrFail()->timezone)->utc() : null;
        $this->editor->update($shipment, [...collect($data)->except('destination_branch')->all(), 'is_priority' => (bool) ($data['is_priority'] ?? false), 'destination_branch_id' => $branch?->id, 'expected_delivery_at' => $expected]);

        // A new destination may have moved the shipment out of this person's branches.
        return Shipment::query()->visibleTo($request->user())->whereKey($shipment->id)->exists()
            ? redirect()->route('tenant.shipments.show', $shipment)->with('status', __('Shipment saved.'))
            : redirect()->route('tenant.shipments.index')->with('status', __('Shipment saved. It now belongs to another branch.'));
    }

    public function status(Request $request, Shipment $shipment): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:40'], 'from' => ['required', 'string', 'max:40'], 'operation_id' => ['required', 'uuid'],
            'branch' => ['nullable', 'string', 'size:26'], 'remarks' => ['nullable', 'string', 'max:500'], 'received_by' => ['nullable', 'string', 'max:120'],
            'file' => ['nullable', ...self::FILE],
        ]);
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($data, $shipment, $user, $request) {
            $event = $this->machine->move($shipment, $data['to'], $user, [
                'operation_id' => $data['operation_id'], 'expected' => $data['from'], 'branch' => $this->workplace($user, $data['branch'] ?? null),
                'remarks' => $data['remarks'] ?? null, 'received_by' => $data['received_by'] ?? null,
            ]);

            if ($request->hasFile('file') && $event->wasRecentlyCreated) {
                $this->editor->attach($shipment, $user, $request->file('file'), $event);
            }
        });

        return back()->with('status', __('Status changed to ":status".', ['status' => $this->machine->statuses()[$shipment->status]->label]));
    }

    public function correct(Request $request, Shipment $shipment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'operation_id' => ['required', 'uuid']]);
        $this->machine->correct($shipment, $request->user(), $data['reason'], $data['operation_id']);

        return back()->with('status', __('Reopened as ":status".', ['status' => $this->machine->statuses()[$shipment->status]->label]));
    }

    /** Many parcels, one status: for scanning a trolley or a bag. */
    public function many(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('tenant.shipments.many', [
            'statuses' => $this->machine->statuses()->filter(fn ($s) => $s->category !== StatusCategory::Booked && ! $s->category->isHandOver() && $user->hasPermission($s->permission)),
            'workplaces' => $this->access->workplaces($user), 'operation' => (string) Str::uuid(), 'results' => $request->session()->get('results'),
        ]);
    }

    public function updateMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'numbers' => ['required', 'string', 'max:20000'], 'to' => ['required', 'string', 'max:40'], 'branch' => ['nullable', 'string', 'size:26'],
            'remarks' => ['nullable', 'string', 'max:500'], 'operation_id' => ['required', 'uuid'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $numbers = array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\s,;]+/', strtoupper($data['numbers'])) ?: []))));

        if (count($numbers) > self::UPDATE_LIMIT) {
            throw new DomainRuleViolation(__('Up to :count parcels at a time.', ['count' => self::UPDATE_LIMIT]));
        }

        $branch = $this->workplace($user, $data['branch'] ?? null);
        // Every company shipment can be looked up here by its exact number: a parcel that arrives may belong to no branch of this person yet. The state machine decides what they may do with it.
        $found = Shipment::query()->whereIn('tracking_no', $numbers)->get()->keyBy('tracking_no');
        $pieces = ShipmentPiece::query()->whereIn('barcode', array_diff($numbers, $found->keys()->all()))->pluck('shipment_id', 'barcode');
        $byPiece = $pieces->isEmpty() ? collect() : Shipment::query()->findMany($pieces->values())->keyBy('id');
        $results = [];
        $handled = [];

        foreach ($numbers as $number) {
            $shipment = $found->get($number) ?? $byPiece->get($pieces[$number] ?? 0);

            if (! $shipment || isset($handled[$shipment->id])) {
                $results[] = $shipment ? [$number, true, __('Same shipment as :number', ['number' => $shipment->tracking_no])] : [$number, false, __('Not found')];

                continue;
            }

            $handled[$shipment->id] = true;

            try {
                $this->machine->move($shipment, $data['to'], $user, [
                    'operation_id' => Uuid::uuid5($data['operation_id'], $shipment->ulid.$data['to'])->toString(), 'branch' => $branch, 'remarks' => $data['remarks'] ?? null,
                ]);
                $results[] = [$number, true, $this->machine->statuses()[$data['to']]->label];
            } catch (DomainRuleViolation $e) {
                $results[] = [$number, false, $e->getMessage()];
            }
        }

        $failed = array_values(array_filter($results, fn ($r) => ! $r[1]));

        return redirect()->route('tenant.shipments.many')->with('results', $results)->withInput([
            'to' => $data['to'], 'branch' => $data['branch'] ?? null, 'remarks' => $data['remarks'] ?? null, 'numbers' => implode("\n", array_column($failed, 0)),
        ]);
    }

    public function attach(Request $request, Shipment $shipment): RedirectResponse
    {
        $request->validate(['file' => ['required', ...self::FILE]]);
        $this->editor->attach($shipment, $request->user(), $request->file('file'));

        return back()->with('status', __('File added.'));
    }

    public function attachment(Shipment $shipment, string $attachment, TenantStorage $storage): StreamedResponse
    {
        return $storage->download($this->file($shipment, $attachment)->file);
    }

    public function detach(Shipment $shipment, string $attachment): RedirectResponse
    {
        $this->editor->detach($this->file($shipment, $attachment), $shipment);

        return back()->with('status', __('File removed.'));
    }

    /** Labels (one per piece) or airway bills, for one shipment or a selection from the list. */
    public function print(Request $request, string $document): View
    {
        $ids = $request->validate(['s' => ['required', 'array', 'min:1', 'max:'.self::PRINT_LIMIT], 's.*' => ['string', 'size:26'], 'paper' => ['nullable', Rule::in(['label', 'a4'])]]);
        $shipments = Shipment::query()->visibleTo($request->user())->whereIn('ulid', $ids['s'])->with(['pieces', 'service', 'parcelCategory', 'origin', 'destination', 'merchant', 'charges'])->orderBy('id')->get();
        abort_if($shipments->isEmpty(), 404);

        return view("tenant.shipments.print-{$document}", ['shipments' => $shipments, 'paper' => $ids['paper'] ?? 'label']);
    }

    public function saveFilter(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'query' => ['required', 'array']]);
        $filters = array_filter(validator($data['query'], ShipmentFilters::rules())->validate());

        if ($filters === []) {
            throw new DomainRuleViolation(__('Set at least one filter before saving.'));
        }

        SavedFilter::query()->updateOrCreate(['user_id' => $request->user()->id, 'page' => 'shipments', 'name' => $data['name']], ['query' => $filters]);

        return redirect()->route('tenant.shipments.index', $filters)->with('status', __('Filter ":name" saved.', ['name' => $data['name']]));
    }

    public function deleteFilter(Request $request, SavedFilter $filter): RedirectResponse
    {
        abort_unless($filter->user_id === $request->user()->id, 404);
        $filter->delete();

        return redirect()->route('tenant.shipments.index')->with('status', __('Filter deleted.'));
    }

    private function file(Shipment $shipment, string $ulid): ShipmentAttachment
    {
        return $shipment->attachments()->with('file')->where('ulid', $ulid)->firstOrFail();
    }

    private function workplace(User $user, ?string $ulid): ?Branch
    {
        return $ulid === null || $ulid === '' ? null
            : ($this->access->workplaces($user)->firstWhere('ulid', $ulid) ?? throw new DomainRuleViolation(__('Choose a branch you work with.')));
    }
}
