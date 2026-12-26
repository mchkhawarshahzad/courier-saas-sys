<?php

namespace App\Modules\Partners\Http;

use App\Core\Support\Period;
use App\Modules\Branches\Models\Branch;
use App\Modules\Carriers\Models\CarrierAccount;
use App\Modules\Finance\Document;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerBalance;
use App\Modules\Finance\Places;
use App\Modules\Identity\Models\User;
use App\Modules\Partners\Models\CommissionEntry;
use App\Modules\Partners\Models\CommissionRule;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerAgreement;
use App\Modules\Partners\Models\PartnerStatement;
use App\Modules\Partners\Partners;
use App\Modules\Partners\PartnerStatements;
use App\Modules\Reports\ReportFilters;
use App\Modules\Reports\Reports\FranchisePerformance;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PartnerController
{
    public function __construct(private readonly Partners $partners, private readonly PartnerStatements $statements, private readonly Places $places, private readonly TenantContext $context, private readonly Ledger $ledger) {}

    public function index(Request $request): View|RedirectResponse
    {
        $partners = Partner::query()->visibleTo($request->user())->with('owner', 'branches', 'agreements')->orderByDesc('is_active')->orderBy('name')->get();

        // The owner of a franchise has one page here.
        if ($partners->count() === 1 && $partners[0]->owner_id === $request->user()->id) {
            return redirect()->route('tenant.partners.show', $partners[0]);
        }

        return view('tenant.partners.index', [
            'partners' => $partners, 'owed' => $this->owed($partners->modelKeys()), 'today' => $this->ledger->today(),
            'waiting' => PartnerStatement::query()->whereIn('partner_id', $partners->modelKeys())->whereIn('status', ['prepared', 'approved'])->with('partner')->orderBy('id')->get(),
        ]);
    }

    public function show(Request $request, Partner $partner): View
    {
        $this->authorizeSight($request, $partner);
        $tills = $partner->branches->modelKeys();

        return view('tenant.partners.show', [
            'p' => $partner->load('owner', 'agreements.rules.service', 'agreements.file'), 'today' => $this->ledger->today(), 'operation' => (string) Str::uuid(),
            'month' => $partner->kind === 'franchise' ? (new FranchisePerformance)->of($partner, new ReportFilters($request->user(), Period::lastDays(30))) : null,
            'owed' => $this->owed([$partner->id])[$partner->id] ?? collect(),
            'open' => $this->statements->open($partner), 'accounts' => CarrierAccount::query()->where('partner_id', $partner->id)->orderBy('name')->get(),
            'tills' => $tills === [] ? collect() : LedgerBalance::query()->whereHas('account', fn ($q) => $q->where('purpose', 'branch_cash'))->where('party_type', 'branch')->whereIn('party_id', $tills)->where('amount', '!=', 0)->get(),
            'entries' => CommissionEntry::query()->where('partner_id', $partner->id)->with('shipment', 'branch', 'statement')->orderByDesc('id')->paginate(25),
            'statements' => $partner->statements()->limit(12)->get(),
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request, new Partner(['kind' => 'franchise']));
    }

    public function store(Request $request): RedirectResponse
    {
        $partner = $this->partners->save(new Partner(['kind' => $request->validate(['kind' => ['required', Rule::in(array_keys(Partner::KINDS))]])['kind']]), ...$this->validated($request, null));

        return redirect()->route('tenant.partners.show', $partner)->with('status', __(':name added. Now add the agreement.', ['name' => $partner->name]));
    }

    public function edit(Request $request, Partner $partner): View
    {
        $this->authorizeSight($request, $partner);

        return $this->form($request, $partner);
    }

    public function update(Request $request, Partner $partner): RedirectResponse
    {
        $this->authorizeSight($request, $partner);
        $this->partners->save($partner, ...$this->validated($request, $partner));

        return redirect()->route('tenant.partners.show', $partner)->with('status', __(':name saved.', ['name' => $partner->name]));
    }

    public function agreement(Request $request, Partner $partner): View
    {
        $this->authorizeSight($request, $partner);

        return view('tenant.partners.agreement', ['p' => $partner, 'services' => ServiceType::query()->orderBy('name')->pluck('name', 'ulid'), 'today' => $this->ledger->today(), 'currency' => $this->context->tenantOrFail()->currency,
            'last' => $partner->agreements()->with('rules.service')->first()]);
    }

    public function agree(Request $request, Partner $partner): RedirectResponse
    {
        $this->authorizeSight($request, $partner);
        $data = $request->validate([
            'number' => ['required', 'string', 'max:60'], 'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'note' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'], 'rules' => ['required', 'array', 'min:1', 'max:60'],
            'rules.*.event' => ['required', Rule::in($partner->kind === 'franchise' ? array_keys(CommissionRule::EVENTS) : ['delivery'])], 'rules.*.service' => ['nullable', 'string', 'size:26'],
            'rules.*.type' => ['required', Rule::in(array_keys(CommissionRule::TYPES))], 'rules.*.value' => ['required', 'decimal:0,4', 'gt:0', 'lt:1000000'],
        ], ['rules.required' => __('Add at least one commission.')], ['starts_on' => __('first day'), 'ends_on' => __('last day'), 'rules.*.value' => __('amount')]);
        $services = ServiceType::query()->pluck('id', 'ulid');
        $rules = $seen = [];

        foreach ($data['rules'] as $i => $r) {
            $key = $r['event'].'|'.($r['service'] ?? '');
            $fail = match (true) {
                $r['type'] === 'percent' && bccomp($r['value'], '100', 4) > 0 => __('A percentage cannot be above 100.'),
                $r['event'] === 'revenue' && $r['type'] !== 'percent' => __('A share of revenue is a percentage.'),
                isset($seen[$key]) => __('There is a commission for this already.'),
                ($r['service'] ?? null) !== null && ! isset($services[$r['service']]) => __('Choose a service.'),
                default => null,
            };

            if ($fail) {
                return back()->withInput()->withErrors(["rules.$i.value" => $fail]);
            }

            $seen[$key] = true;
            $rules[] = ['event' => $r['event'], 'service_type_id' => $services[$r['service'] ?? ''] ?? null, 'type' => $r['type'], 'value' => $r['value']];
        }

        $this->partners->agree($request->user(), $partner, [...collect($data)->only('number', 'starts_on')->all(), 'ends_on' => $data['ends_on'] ?? null, 'note' => $data['note'] ?? null], $rules, $request->file('file'));

        return redirect()->route('tenant.partners.show', $partner)->with('status', __('Agreement added.'));
    }

    public function end(Request $request, Partner $partner, PartnerAgreement $agreement): RedirectResponse
    {
        $this->authorizeSight($request, $partner, $agreement);
        $this->partners->end($agreement, $request->validate(['ends_on' => ['required', 'date_format:Y-m-d']], [], ['ends_on' => __('last day')])['ends_on']);

        return back()->with('status', __('The last day is set. Nothing is earned after it.'));
    }

    public function remove(Request $request, Partner $partner, PartnerAgreement $agreement): RedirectResponse
    {
        $this->authorizeSight($request, $partner, $agreement);
        $this->partners->remove($agreement);

        return back()->with('status', __('Agreement removed.'));
    }

    public function file(Request $request, Partner $partner, PartnerAgreement $agreement, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $partner, $agreement);

        return $storage->download($agreement->file ?? abort(404));
    }

    public function prepare(Request $request, Partner $partner): RedirectResponse
    {
        $this->authorizeSight($request, $partner);
        $data = $request->validate(['currency' => ['required', 'string', 'size:3'], 'through' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->ledger->today()], 'amount' => ['nullable', 'decimal:0,4'], 'note' => ['nullable', 'required_with:amount', 'string', 'max:160'], 'operation_id' => ['required', 'uuid']],
            ['note.required_with' => __('Say what the adjustment is for.'), 'through.before_or_equal' => __('Choose today or an earlier day.')], ['through' => __('last day'), 'amount' => __('adjustment')]);
        $statement = $this->statements->prepare($request->user(), $partner, $data['currency'], $data['through'], ['amount' => $data['amount'] ?? null, 'note' => $data['note'] ?? null], $data['operation_id']);

        return redirect()->route('tenant.partners.statements.show', [$partner, $statement])->with('status', __('Prepared. Someone else must approve it.'));
    }

    public function statement(Request $request, Partner $partner, PartnerStatement $statement): View
    {
        $this->authorizeSight($request, $partner, $statement);
        $sources = $statement->status === 'approved' && $request->user()->hasPermission('settlements.pay') ? $this->places->options($request->user(), currency: $statement->currency) : [];

        return view('tenant.partners.statement', ['p' => $partner, 's' => $statement->load('entries.shipment', 'entries.branch', 'invoices.account', 'collections.shipment', 'preparer', 'approver', 'till', 'bank'), 'sources' => $sources]);
    }

    public function pdf(Request $request, Partner $partner, PartnerStatement $statement, Document $document): Response
    {
        $this->authorizeSight($request, $partner, $statement);
        abort_unless(in_array($statement->status, ['approved', 'paid'], true), 404);

        return $document->pdf('tenant.partners.pdf', $statement->number, ['p' => $partner, 's' => $statement->load('entries.shipment', 'invoices.account', 'collections.shipment', 'till', 'bank')]);
    }

    public function approve(Request $request, Partner $partner, PartnerStatement $statement): RedirectResponse
    {
        $this->authorizeSight($request, $partner, $statement);
        $this->statements->approve($request->user(), $statement);

        return back()->with('status', __('Approved. It can be settled now.'));
    }

    public function discard(Request $request, Partner $partner, PartnerStatement $statement): RedirectResponse
    {
        $this->authorizeSight($request, $partner, $statement);
        $this->statements->discard($statement);

        return back()->with('status', __('Discarded. The commissions wait for the next statement.'));
    }

    public function pay(Request $request, Partner $partner, PartnerStatement $statement): RedirectResponse
    {
        $this->authorizeSight($request, $partner, $statement);
        $data = $request->validate(['from' => ['required', 'string'], 'reference' => [Rule::requiredIf(str_starts_with((string) $request->input('from'), 'bank:')), 'nullable', 'string', 'max:100']], ['reference.required' => __('Enter the reference of the bank transfer.')]);
        $this->statements->pay($request->user(), $statement, $this->places->find($request->user(), $data['from']), $data['reference'] ?? null);

        return back()->with('status', __('Settled.'));
    }

    private function authorizeSight(Request $request, Partner $partner, PartnerAgreement|PartnerStatement|null $part = null): void
    {
        abort_unless(Partner::query()->visibleTo($request->user())->whereKey($partner->id)->exists() && ($part === null || $part->partner_id === $partner->id), 404);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<array-key, Collection<int, LedgerBalance>> what the ledger owes, by partner
     */
    private function owed(array $ids): Collection
    {
        return LedgerBalance::query()->whereHas('account', fn ($q) => $q->where('purpose', 'partner_payable'))->where('party_type', 'partner')->whereIn('party_id', $ids)->where('amount', '!=', 0)->orderBy('currency')->get()->toBase()->groupBy('party_id');
    }

    private function form(Request $request, Partner $partner): View
    {
        return view('tenant.partners.form', [
            'p' => $partner, 'chosen' => $partner->exists ? $partner->branches->pluck('ulid')->all() : [],
            'branches' => Branch::query()->visibleTo($request->user())->where(fn ($q) => $q->whereNull('partner_id')->when($partner->exists, fn ($q) => $q->orWhere('partner_id', $partner->id)))->orderBy('name')->get(),
            'owners' => User::query()->staff()->where('is_active', true)->whereNotIn('id', Partner::query()->whereNotNull('owner_id')->when($partner->exists, fn ($q) => $q->whereKeyNot($partner->id))->select('owner_id'))->orderBy('name')->pluck('name', 'ulid'),
        ]);
    }

    /** @return array{data: array<string, mixed>, branches: list<string>} */
    private function validated(Request $request, ?Partner $partner): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $visible = Branch::query()->visibleTo($request->user())->pluck('ulid')->all();
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{2,12}\z/', Rule::unique('partners')->ignore($partner?->id)->where('tenant_id', $this->context->idOrFail())], 'name' => ['required', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email:rfc', 'max:191'], 'tax_number' => ['nullable', 'string', 'max:60'], 'bank_details' => ['nullable', 'string', 'max:500'],
            'owner' => ['nullable', 'string', 'size:26'], 'is_active' => ['nullable', 'boolean'], 'branches' => ['nullable', 'array', 'max:300'], 'branches.*' => [Rule::in($visible)],
        ], ['code.regex' => __('Use 2 to 12 letters and digits.')]);
        $owner = ($data['owner'] ?? null) ? User::query()->staff()->where('ulid', $data['owner'])->firstOrFail()->id : null;

        if ($owner !== null && Partner::query()->where('owner_id', $owner)->when($partner, fn ($q) => $q->whereKeyNot($partner->id))->exists()) {
            throw ValidationException::withMessages(['owner' => __('This person owns another franchise.')]);
        }

        return ['data' => [...collect($data)->except('owner', 'is_active', 'branches')->all(), 'owner_id' => $owner, 'is_active' => (bool) ($data['is_active'] ?? false)], 'branches' => array_values($data['branches'] ?? [])];
    }
}
