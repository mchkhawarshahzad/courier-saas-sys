<?php

namespace App\Modules\Pricing\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Support\Regions;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\PriceZone;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\RateRule;
use App\Modules\Pricing\Models\RateSurcharge;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quoter;
use App\Modules\Pricing\RateCards;
use App\Modules\Pricing\Route as ParcelRoute;
use App\Modules\Shipments\Models\ServiceType;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PricingController
{
    private const MONEY = ['nullable', 'decimal:0,4', 'min:0', 'max:999999999'];

    public function __construct(private readonly RateCards $cards, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function index(PriceBook $book): View
    {
        return view('tenant.prices.index', [
            'cards' => RateCard::query()->with(['merchant', 'versions'])->orderByDesc('is_active')->orderByRaw('merchant_id is not null')->orderBy('name')->paginate(50),
            'currencies' => $book->currencies(), 'merchants' => Merchant::query()->where('status', 'active')->orderBy('business_name')->limit(1000)->get(),
        ]);
    }

    public function store(Request $request, PriceBook $book): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'currency' => ['required', Rule::in($book->currencies())], 'merchant' => ['nullable', 'string', 'size:26'], 'copy' => ['nullable', 'string', 'size:26'],
        ]);
        $merchant = ($data['merchant'] ?? null) ? Merchant::query()->where('ulid', $data['merchant'])->firstOrFail() : null;
        $copy = ($data['copy'] ?? null) ? RateCard::query()->with('versions')->where('ulid', $data['copy'])->firstOrFail() : null;

        if ($copy && $copy->currency !== $data['currency']) {
            throw new DomainRuleViolation(__('Prices can only be copied from a list in the same currency.'));
        }

        $card = $this->cards->create($data['name'], $data['currency'], $merchant, $copy?->current() ?? $copy?->versions->first());

        return redirect()->route('tenant.prices.version', $this->cards->draft($card))->with('status', __('Price list created. Add prices, then publish it.'));
    }

    public function show(RateCard $card): View
    {
        $card->load(['merchant', 'versions.publisher']);

        return view('tenant.prices.show', ['card' => $card, 'current' => $card->current()?->load(['card', 'rules.slabs', 'rules.service', 'rules.fromZone', 'rules.toZone', 'surcharges.zone'])]);
    }

    public function active(Request $request, RateCard $card): RedirectResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $this->cards->setActive($card, $active);

        return back()->with('status', $active ? __('The price list is in use.') : __('The price list is no longer used.'));
    }

    public function draft(RateCard $card): RedirectResponse
    {
        return redirect()->route('tenant.prices.version', $this->cards->draft($card));
    }

    public function version(Request $request, RateCardVersion $version): View
    {
        $version->load(['card.merchant', 'publisher', 'rules.slabs', 'rules.service', 'rules.fromZone', 'rules.toZone', 'surcharges.zone']);

        return view('tenant.prices.version', [
            'version' => $version, 'today' => now($this->context->tenantOrFail()->timezone)->toDateString(),
            'editor' => $version->status === 'draft' && $request->user()->hasPermission('pricing.manage') ? $this->editor($version) : null,
        ]);
    }

    public function save(Request $request, RateCardVersion $version): JsonResponse
    {
        $place = fn (string $side) => [
            "rules.*.{$side}_kind" => ['required', Rule::in(array_keys(RateRule::KINDS))], "rules.*.{$side}_country" => ['nullable', Rule::in(array_keys(Regions::countries()))],
            "rules.*.{$side}_city" => ['nullable', 'string', 'max:120'], "rules.*.{$side}_zone" => ['nullable', 'string', 'size:26'],
        ];
        $data = $request->validate([
            'weight_step' => ['required', 'decimal:0,3', 'gt:0', 'max:100'], 'note' => ['nullable', 'string', 'max:255'],
            'rules' => ['present', 'array', 'max:500'], 'rules.*.service' => ['required', 'string', 'size:26'], 'rules.*.scope' => ['nullable', Rule::in(['domestic', 'international'])], ...$place('from'), ...$place('to'),
            'rules.*.free_km' => ['nullable', 'decimal:0,2', 'min:0', 'max:99999'], 'rules.*.per_km' => self::MONEY, 'rules.*.extra_piece' => self::MONEY, 'rules.*.minimum' => self::MONEY,
            'rules.*.slabs' => ['present', 'array', 'max:60'], 'rules.*.slabs.*.weight_to' => ['nullable', 'decimal:0,3', 'gt:0', 'max:99999'], 'rules.*.slabs.*.amount' => ['required', ...array_slice(self::MONEY, 1)],
            'rules.*.slabs.*.step' => ['nullable', 'decimal:0,3', 'gt:0', 'max:1000'], 'rules.*.slabs.*.per_step' => self::MONEY,
            'surcharges' => ['present', 'array', 'max:60'], 'surcharges.*.kind' => ['required', Rule::in(array_keys(RateSurcharge::KINDS))], 'surcharges.*.name' => ['required', 'string', 'max:60'],
            'surcharges.*.basis' => ['required', Rule::in(array_keys(RateSurcharge::BASES))], 'surcharges.*.value' => ['required', ...array_slice(self::MONEY, 1)], 'surcharges.*.minimum' => self::MONEY, 'surcharges.*.maximum' => self::MONEY,
            'surcharges.*.zone' => ['nullable', 'string', 'size:26'], 'surcharges.*.service' => ['nullable', 'string', 'size:26'], 'surcharges.*.is_taxable' => ['boolean'],
        ], [
            'required' => __('Fill this in.'), 'decimal' => __('Enter a number such as 2.5.'), 'gt' => __('Must be more than 0.'), 'min' => __('Must not be below 0.'), 'max' => __('This is too large or too long.'),
        ]);
        $this->cards->save($version, $data);

        return response()->json(['message' => __('Draft saved.')]);
    }

    public function publish(Request $request, RateCardVersion $version): RedirectResponse
    {
        $from = $request->validate(['from' => ['required', 'date_format:Y-m-d']])['from'];
        $this->cards->publish($version, $request->user(), $from);

        return redirect()->route('tenant.prices.show', $version->card)->with('status', __('Version :n is published.', ['n' => $version->version]));
    }

    public function discard(RateCardVersion $version): RedirectResponse
    {
        $card = $version->card;
        $this->cards->discard($version);

        return redirect()->route('tenant.prices.show', $card)->with('status', __('Draft deleted.'));
    }

    public function tryOut(RateCardVersion $version, Quoter $quoter): View
    {
        return view('tenant.prices.try', ['version' => $version, 'rows' => $this->cards->tryOut($version, $quoter)]);
    }

    public function calculator(Request $request, PriceBook $book, Quoter $quoter): View
    {
        $quote = $problem = null;
        $services = ServiceType::query()->where('is_active', true)->orderBy('name')->get();
        $merchants = Merchant::query()->orderBy('business_name')->limit(1000)->get();

        if ($request->has('weight')) {
            $in = $request->validate([
                'service' => ['required', Rule::in($services->pluck('ulid'))], 'merchant' => ['nullable', Rule::in($merchants->pluck('ulid'))], 'currency' => ['required', Rule::in($book->currencies())],
                'from_country' => ['required', Rule::in(array_keys(Regions::countries()))], 'to_country' => ['required', Rule::in(array_keys(Regions::countries()))], 'from_city' => ['nullable', 'string', 'max:120'], 'to_city' => ['nullable', 'string', 'max:120'],
                'weight' => ['required', 'decimal:0,3', 'gt:0', 'max:99999'], 'km' => ['nullable', 'decimal:0,2', 'min:0', 'max:40000'], 'cod' => self::MONEY, 'value' => self::MONEY, 'code' => ['nullable', 'string', 'max:30'],
            ]);

            try {
                $route = new ParcelRoute(['country' => $in['from_country'], 'city' => $in['from_city'] ?? ''], ['country' => $in['to_country'], 'city' => $in['to_city'] ?? ''], $in['km'] ?? null);
                $quote = $quoter->quote($book, $services->firstWhere('ulid', $in['service']), $route, [['weight' => $in['weight']]],
                    ['cod_amount' => $in['cod'] ?? null, 'insured' => filled($in['value'] ?? null), 'declared_value' => $in['value'] ?? null, 'promo_code' => $in['code'] ?? null], $in['currency'], $merchants->firstWhere('ulid', $in['merchant'] ?? null)?->id);
            } catch (DomainRuleViolation $e) {
                $problem = $e->getMessage();
            }
        }

        return view('tenant.prices.calculator', [
            'services' => $services, 'merchants' => $merchants, 'currencies' => $book->currencies(), 'country' => $book->tenant->country, 'quote' => $quote, 'problem' => $problem,
            'list' => $quote?->versionId ? RateCardVersion::query()->with('card')->find($quote->versionId) : null, 'rule' => $quote?->rule?->load('fromZone', 'toZone'),
        ]);
    }

    public function areas(): View
    {
        return view('tenant.prices.areas', ['zones' => PriceZone::query()->with('places')->orderBy('name')->get()]);
    }

    public function area(?PriceZone $zone = null): View
    {
        return view('tenant.prices.area', ['zone' => $zone ?? new PriceZone, 'country' => $this->context->tenantOrFail()->country]);
    }

    public function saveArea(Request $request, ?PriceZone $zone = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('price_zones')->where('tenant_id', $this->context->tenantOrFail()->id)->ignore($zone?->id)], 'places' => ['required', 'array', 'max:500'],
            'places.*.country' => ['required', Rule::in(array_keys(Regions::countries()))], 'places.*.city' => ['nullable', 'string', 'max:120'], 'places.*.postal_prefix' => ['nullable', 'string', 'max:12'],
        ], ['places.required' => __('Add at least one place.')]);
        $zone ??= new PriceZone;
        DB::transaction(function () use ($zone, $data) {
            $before = $zone->exists ? $zone->places()->get(['country', 'city', 'postal_prefix'])->toArray() : [];
            $zone->fill(['name' => $data['name']])->save();
            $zone->places()->delete();

            foreach ($data['places'] as $place) {
                $zone->places()->create(['country' => $place['country'], 'city' => ($place['city'] ?? null) ?: null, 'postal_prefix' => ($place['postal_prefix'] ?? null) ?: null]);
            }

            $this->audit->record('price_zone.saved', "Saved the price area {$zone->name}", $zone, ['places' => $before], ['places' => $data['places']]);
        });

        return redirect()->route('tenant.prices.areas')->with('status', __('Area saved.'));
    }

    public function destroyArea(PriceZone $zone): RedirectResponse
    {
        if (RateRule::query()->where('from_zone_id', $zone->id)->orWhere('to_zone_id', $zone->id)->exists() || RateSurcharge::query()->where('price_zone_id', $zone->id)->exists()) {
            throw new DomainRuleViolation(__('Prices use this area, so it stays.'));
        }

        DB::transaction(function () use ($zone) {
            $zone->places()->delete();
            $zone->delete();
            $this->audit->record('price_zone.deleted', "Deleted the price area {$zone->name}", $zone);
        });

        return back()->with('status', __('Area deleted.'));
    }

    public function taxes(): View
    {
        return view('tenant.prices.taxes', ['taxes' => TaxRate::query()->orderByRaw('valid_to is not null')->orderBy('name')->get(), 'today' => now($this->context->tenantOrFail()->timezone)->toDateString()]);
    }

    public function storeTax(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'], 'percent' => ['required', 'decimal:0,4', 'gt:0', 'max:100'], 'applies_to' => ['required', Rule::in(array_keys(TaxRate::APPLIES))],
            'country' => ['nullable', Rule::in(array_keys(Regions::countries()))], 'valid_from' => ['nullable', 'date_format:Y-m-d'], 'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ]);
        $tax = TaxRate::create($data);
        $this->audit->record('tax.created', "Added the tax {$tax->name} {$data['percent']}%", $tax, [], $data);

        return back()->with('status', __('Tax added.'));
    }

    /** A tax ends; it is not edited, so earlier shipments stay explainable. */
    public function endTax(Request $request, TaxRate $tax): RedirectResponse
    {
        $day = $request->validate(['valid_to' => ['required', 'date_format:Y-m-d', $tax->valid_from ? 'after_or_equal:'.$tax->valid_from->toDateString() : 'after:2000-01-01']])['valid_to'];
        $tax->update(['valid_to' => $day]);
        $this->audit->recordChanges('tax.ended', "Set the last day of the tax {$tax->name}", $tax);

        return back()->with('status', __('Tax changed.'));
    }

    public function promotions(PriceBook $book): View
    {
        return view('tenant.prices.promotions', [
            'promotions' => Promotion::query()->with('service', 'merchant')->orderByDesc('is_active')->orderByDesc('starts_on')->paginate(50), 'today' => $book->day, 'currency' => $book->tenant->currency,
            'services' => ServiceType::query()->where('is_active', true)->orderBy('name')->get(), 'merchants' => Merchant::query()->where('status', 'active')->orderBy('business_name')->limit(1000)->get(),
        ]);
    }

    public function storePromotion(Request $request): RedirectResponse
    {
        $tenant = $this->context->tenantOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'], 'code' => ['nullable', 'string', 'alpha_dash:ascii', 'max:30', Rule::unique('promotions')->where('tenant_id', $tenant->id)], 'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'decimal:0,4', 'gt:0', $request->input('kind') === 'percent' ? 'max:100' : 'max:999999999'], 'maximum' => self::MONEY, 'minimum_order' => self::MONEY, 'service' => ['nullable', 'string', 'size:26'], 'merchant' => ['nullable', 'string', 'size:26'],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'], 'usage_limit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
        ]);
        $promotion = Promotion::create([
            ...array_diff_key($data, ['service' => 1, 'merchant' => 1]), 'code' => filled($data['code'] ?? null) ? strtoupper($data['code']) : null, 'currency' => $tenant->currency,
            'service_type_id' => filled($data['service'] ?? null) ? ServiceType::query()->where('ulid', $data['service'])->firstOrFail()->id : null, 'merchant_id' => filled($data['merchant'] ?? null) ? Merchant::query()->where('ulid', $data['merchant'])->firstOrFail()->id : null,
        ]);
        $this->audit->record('promotion.created', "Added the promotion {$promotion->name}", $promotion, [], $data);

        return back()->with('status', __('Promotion added.'));
    }

    public function togglePromotion(Request $request, Promotion $promotion): RedirectResponse
    {
        $promotion->update(['is_active' => (bool) $request->validate(['active' => ['required', 'boolean']])['active']]);
        $this->audit->recordChanges('promotion.updated', ($promotion->is_active ? 'Started' : 'Stopped')." the promotion {$promotion->name}", $promotion);

        return back()->with('status', $promotion->is_active ? __('Promotion started.') : __('Promotion stopped.'));
    }

    public function currencies(PriceBook $book): View
    {
        return view('tenant.prices.currencies', [
            'base' => $book->tenant->currency, 'today' => $book->day, 'names' => Regions::currencies(),
            'rates' => ExchangeRate::query()->where('base_currency', $book->tenant->currency)->orderByDesc('effective_on')->orderByDesc('id')->paginate(50), 'current' => array_diff($book->currencies(), [$book->tenant->currency]), 'book' => $book,
        ]);
    }

    public function storeCurrency(Request $request): RedirectResponse
    {
        $base = $this->context->tenantOrFail()->currency;
        $data = $request->validate([
            'currency' => ['required', Rule::in(array_keys(Regions::currencies())), Rule::notIn([$base])], 'rate' => ['required', 'decimal:0,10', 'gt:0', 'max:9999999999'], 'effective_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $rate = ExchangeRate::create([...$data, 'base_currency' => $base, 'created_by' => $request->user()->id]);
        $this->audit->record('exchange_rate.set', "Set 1 {$data['currency']} = {$data['rate']} {$base} from {$data['effective_on']}", $rate, [], $data);

        return back()->with('status', __('Exchange rate saved.'));
    }

    /** @return array<string, mixed> */
    private function editor(RateCardVersion $version): array
    {
        $plain = fn (?string $v) => $v === null ? null : Quoter::plain($v);
        $list = fn (array $of) => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($of), $of);
        $zones = PriceZone::query()->orderBy('name')->get();
        $zone = fn (?int $id) => $id ? $zones->firstWhere('id', $id)?->ulid : null;
        $services = ServiceType::query()->where('is_active', true)->orderBy('name')->get();

        return [
            'url' => route('tenant.prices.version.save', $version), 'currency' => $version->card->currency, 'country' => $this->context->tenantOrFail()->country,
            'services' => $services->map(fn (ServiceType $s) => ['value' => $s->ulid, 'label' => $s->name, 'scope' => $s->scope])->values(), 'countries' => $list(Regions::countries()),
            'zones' => $zones->map(fn (PriceZone $z) => ['value' => $z->ulid, 'label' => $z->name])->values(), 'kinds' => $list(RateSurcharge::KINDS), 'bases' => $list(RateSurcharge::BASES),
            'initial' => [
                'weight_step' => $plain($version->weight_step), 'note' => $version->note,
                'rules' => $version->rules->map(fn (RateRule $r) => [
                    'service' => $r->service->ulid, 'scope' => $r->scope, 'from_kind' => $r->from_kind, 'from_country' => $r->from_country, 'from_city' => $r->from_city, 'from_zone' => $zone($r->from_zone_id),
                    'to_kind' => $r->to_kind, 'to_country' => $r->to_country, 'to_city' => $r->to_city, 'to_zone' => $zone($r->to_zone_id),
                    'free_km' => $plain($r->free_km), 'per_km' => $plain($r->per_km), 'extra_piece' => $plain($r->extra_piece), 'minimum' => $plain($r->minimum),
                    'slabs' => $r->slabs->map(fn ($s) => ['weight_to' => $plain($s->weight_to), 'amount' => $plain($s->amount), 'step' => $plain($s->step), 'per_step' => $plain($s->per_step)])->values(),
                ])->values(),
                'surcharges' => $version->surcharges->map(fn (RateSurcharge $s) => [
                    'kind' => $s->kind, 'name' => $s->name, 'basis' => $s->basis, 'value' => $plain($s->value), 'minimum' => $plain($s->minimum), 'maximum' => $plain($s->maximum), 'zone' => $zone($s->price_zone_id),
                    'service' => $s->service_type_id ? $services->firstWhere('id', $s->service_type_id)?->ulid : null, 'is_taxable' => $s->is_taxable,
                ])->values(),
            ],
        ];
    }
}
