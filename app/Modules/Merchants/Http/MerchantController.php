<?php

namespace App\Modules\Merchants\Http;

use App\Core\Support\Regions;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Billing\Entitlements;
use App\Modules\Branches\BranchAccess;
use App\Modules\Branches\Models\Branch;
use App\Modules\Merchants\Enums\MerchantStatus;
use App\Modules\Merchants\MerchantDocuments;
use App\Modules\Merchants\MerchantManager;
use App\Modules\Merchants\MerchantTeam;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Merchants\Models\MerchantDocument;
use App\Modules\Shipments\BookingRules;
use App\Modules\Shipments\ShipmentFilters;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MerchantController
{
    public function __construct(private readonly MerchantManager $merchants, private readonly TenantContext $context, private readonly BranchAccess $access) {}

    public function index(Request $request, Entitlements $entitlements): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::enum(MerchantStatus::class)]]);
        $tenant = $this->context->tenantOrFail();

        return view('tenant.merchants.index', [
            'merchants' => Merchant::query()->visibleTo($request->user())->with('branch')
                ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereAny(['business_name', 'contact_name', 'code', 'phone', 'email'], 'like', '%'.addcslashes($term, '%_\\').'%'))
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->orderByRaw("status = 'pending' DESC")->orderBy('business_name')->paginate(25)->withQueryString(),
            'filters' => $filters,
            'used' => $entitlements->usage($tenant, 'merchants'), 'limit' => $entitlements->value($tenant, 'merchants'),
        ]);
    }

    public function create(Request $request): View
    {
        return $this->form($request, new Merchant(['country' => $this->context->tenantOrFail()->country]));
    }

    public function store(Request $request): RedirectResponse
    {
        $merchant = $this->merchants->create($request->user(), $this->validated($request));

        return redirect()->route('tenant.merchants.show', $merchant)->with('status', $merchant->status === MerchantStatus::Active
            ? __(':name added.', ['name' => $merchant->business_name]) : __(':name added and waiting for approval.', ['name' => $merchant->business_name]));
    }

    public function show(Request $request, Merchant $merchant): View
    {
        $this->authorizeSight($request, $merchant);

        return view('tenant.merchants.show', [
            'merchant' => $merchant->load(['branch', 'decidedBy', 'documents.file', 'documents.reviewer', 'users' => fn ($q) => $q->where('is_service', false)->with('roles')]), 'keys' => ApiKey::query()->where('merchant_id', $merchant->id)->orderByRaw('revoked_at is not null')->orderByDesc('id')->limit(20)->get(), 'roles' => app(MerchantTeam::class)->roles(),
            'shipments' => $request->user()->hasPermission('shipments.view')
                ? ShipmentFilters::query(['merchant' => $merchant->ulid], $request->user())->with('destination')->latest('id')->limit(10)->get() : null,
        ]);
    }

    public function edit(Request $request, Merchant $merchant): View
    {
        $this->authorizeSight($request, $merchant);

        return $this->form($request, $merchant);
    }

    public function update(Request $request, Merchant $merchant): RedirectResponse
    {
        $this->authorizeSight($request, $merchant);
        $this->merchants->update($merchant, $this->validated($request));

        return redirect()->route('tenant.merchants.show', $merchant)->with('status', __(':name saved.', ['name' => $merchant->business_name]));
    }

    public function decide(Request $request, Merchant $merchant): RedirectResponse
    {
        $this->authorizeSight($request, $merchant);
        $data = $request->validate([
            'status' => ['required', Rule::enum(MerchantStatus::class)],
            'reason' => ['nullable', 'string', 'max:255', Rule::requiredIf(in_array($request->input('status'), ['rejected', 'suspended'], true))],
        ]);
        $this->merchants->decide($request->user(), $merchant, MerchantStatus::from($data['status']), $data['reason'] ?? null);

        return back()->with('status', __(':name is now :status.', ['name' => $merchant->business_name, 'status' => mb_strtolower(__($merchant->status->label()))]));
    }

    public function document(Request $request, Merchant $merchant, MerchantDocument $document, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $merchant);
        abort_unless($document->merchant_id === $merchant->id, 404);

        return $storage->download($document->file);
    }

    public function review(Request $request, Merchant $merchant, MerchantDocument $document, MerchantDocuments $documents): RedirectResponse
    {
        $this->authorizeSight($request, $merchant);
        abort_unless($document->merchant_id === $merchant->id, 404);
        $data = $request->validate(['accepted' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:255', 'required_if:accepted,0']], ['note.required_if' => __('Tell the merchant what is wrong.')]);
        $documents->review($request->user(), $document, (bool) $data['accepted'], $data['note'] ?? null);

        return back()->with('status', $data['accepted'] ? __('Document accepted.') : __('Document not accepted.'));
    }

    private function authorizeSight(Request $request, Merchant $merchant): void
    {
        abort_unless(Merchant::query()->visibleTo($request->user())->whereKey($merchant->id)->exists(), 404);
    }

    private function form(Request $request, Merchant $merchant): View
    {
        return view('tenant.merchants.form', [
            'merchant' => $merchant, 'countries' => Regions::countries(),
            'branches' => $this->access->workplaces($request->user())->mapWithKeys(fn (Branch $b) => [$b->ulid => $b->title()]),
            'everywhere' => $this->access->ids($request->user()) === null,
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $contact = BookingRules::contact();
        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:160'],
            'contact_name' => ['required', 'string', 'max:120'],
            ...collect($contact)->except(['name', 'company'])->all(),
            'tax_number' => ['nullable', 'string', 'max:60'],
            'billing_type' => ['required', Rule::in(array_keys(Merchant::BILLING))],
            // Staff of one branch cannot create a merchant for the whole company.
            'branch' => ['nullable', 'string', 'size:26', Rule::requiredIf($this->access->ids($request->user()) !== null)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['regex' => __('The :attribute is not valid.')], ['line1' => __('address')]);
        $branch = ($data['branch'] ?? null) ? $this->access->workplaces($request->user())->firstWhere('ulid', $data['branch']) : null;
        abort_if(($data['branch'] ?? null) && ! $branch, 422);

        return [...collect($data)->except('branch')->all(), 'branch_id' => $branch?->id];
    }
}
