<?php

namespace App\Modules\Pricing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\PriceZone;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\RateRule;
use App\Modules\Pricing\Models\RateSurcharge;
use App\Modules\Pricing\Models\TaxRate;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/** All prices of a company as they are on one day, read once and shared by many quotes. */
class PriceBook
{
    public readonly Tenant $tenant;

    public readonly string $day;

    /** @var Collection<int, PriceZone> */
    private readonly Collection $zones;

    /** @var Collection<int, TaxRate> */
    public readonly Collection $taxes;

    /** @var Collection<int, Promotion> */
    private readonly Collection $promotions;

    /** @var array<string, string> value of one unit in the base currency */
    private readonly array $rates;

    /** @var array<string, list<RateCardVersion>> */
    private array $versions = [];

    public function __construct(TenantContext $context, ?string $day = null)
    {
        $this->tenant = $context->tenantOrFail();
        $this->day = $day ?? now($this->tenant->timezone)->toDateString();
        $this->zones = PriceZone::query()->with('places')->get()->toBase()->keyBy('id');
        $this->taxes = TaxRate::query()->orderBy('id')->get()->toBase();
        $this->promotions = Promotion::query()->where('is_active', true)->orderBy('id')->get()->toBase();
        $this->rates = [...ExchangeRate::query()->where('base_currency', $this->tenant->currency)->where('effective_on', '<=', $this->day)
            ->orderBy('effective_on')->orderBy('id')->get()->mapWithKeys(fn (ExchangeRate $r) => [$r->currency => $r->rate])->all(), $this->tenant->currency => '1'];
    }

    /** @return list<string> the base currency first, then those with an exchange rate */
    public function currencies(): array
    {
        return array_values(array_unique([$this->tenant->currency, ...array_keys($this->rates)]));
    }

    /** Units of $to for one unit of $from. */
    public function factor(string $from, string $to): BigDecimal
    {
        foreach ([$from, $to] as $currency) {
            if (! isset($this->rates[$currency])) {
                throw new DomainRuleViolation(__('There is no exchange rate for :currency. Add one under Prices, Currencies.', ['currency' => $currency]));
            }
        }

        return $from === $to ? BigDecimal::one() : BigDecimal::of($this->rates[$from])->dividedBy($this->rates[$to], 10, RoundingMode::HalfUp);
    }

    /**
     * Price lists that may apply, best first: the merchant's contract, then the company's own, each in the wanted currency before others.
     *
     * @return list<RateCardVersion>
     */
    public function versionsFor(?int $merchantId, string $currency): array
    {
        return $this->versions["{$merchantId}|{$currency}"] ??= RateCard::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('merchant_id')->when($merchantId, fn ($q) => $q->orWhere('merchant_id', $merchantId)))
            ->with(['versions' => fn ($q) => $q->where('status', 'published'), 'versions.rules.slabs', 'versions.surcharges'])->get()
            ->filter(fn (RateCard $c) => isset($this->rates[$c->currency]))
            ->sortBy(fn (RateCard $c) => [$c->merchant_id === null, $c->currency !== $currency, $c->currency !== $this->tenant->currency, $c->id])
            ->map(fn (RateCard $c) => $c->versions->first(fn (RateCardVersion $v) => $v->validOn($this->day))?->setRelation('card', $c))
            ->filter()->values()->all();
    }

    /** The most exact rule for this service and route. */
    public function rule(RateCardVersion $version, int $serviceId, Route $route): ?RateRule
    {
        return $version->rules->filter(fn (RateRule $r) => $r->service_type_id === $serviceId && in_array($r->scope, [null, $route->scope()], true)
            && $this->matches($r, 'from', $route->from) && $this->matches($r, 'to', $route->to))
            ->sortBy([
                fn (RateRule $a, RateRule $b) => RateRule::KINDS[$b->to_kind] <=> RateRule::KINDS[$a->to_kind],
                fn (RateRule $a, RateRule $b) => RateRule::KINDS[$b->from_kind] <=> RateRule::KINDS[$a->from_kind],
                fn (RateRule $a, RateRule $b) => ($a->scope === null) <=> ($b->scope === null),
                fn (RateRule $a, RateRule $b) => $a->position <=> $b->position,
            ])->first();
    }

    /** A surcharge for an area applies when either end of the route lies in it. */
    public function applies(RateSurcharge $surcharge, int $serviceId, Route $route): bool
    {
        return in_array($surcharge->service_type_id, [null, $serviceId], true)
            && ($surcharge->price_zone_id === null || $this->inZone($surcharge->price_zone_id, $route->to) || $this->inZone($surcharge->price_zone_id, $route->from));
    }

    /** @return Collection<int, Promotion> promotions this booking may use. With a code, only the one it names. */
    public function promotions(int $serviceId, ?int $merchantId, ?string $code): Collection
    {
        $fits = fn (Promotion $p) => $p->runs($this->day) && in_array($p->service_type_id, [null, $serviceId], true) && in_array($p->merchant_id, [null, $merchantId], true);

        if (filled($code)) {
            $named = $this->promotions->first(fn (Promotion $p) => $p->code !== null && strcasecmp($p->code, trim((string) $code)) === 0 && $fits($p));

            return collect([$named ?? throw new DomainRuleViolation(__('The code ":code" is not valid for this booking.', ['code' => $code]))]);
        }

        return $this->promotions->filter(fn (Promotion $p) => $p->code === null && $fits($p))->values();
    }

    /** @param  array{country: string, city?: ?string, postal_code?: ?string}  $place */
    private function matches(RateRule $rule, string $side, array $place): bool
    {
        $get = fn (string $key) => $rule->getAttribute("{$side}_{$key}");

        return match ($get('kind')) {
            'country' => $get('country') === $place['country'],
            'city' => $get('country') === $place['country'] && mb_strtolower((string) $get('city')) === mb_strtolower(trim((string) ($place['city'] ?? ''))),
            'zone' => $this->inZone($get('zone_id'), $place),
            default => true,
        };
    }

    /** @param  array{country: string, city?: ?string, postal_code?: ?string}  $place */
    private function inZone(int $zoneId, array $place): bool
    {
        return (bool) $this->zones->get($zoneId)?->covers($place['country'], (string) ($place['city'] ?? ''), (string) ($place['postal_code'] ?? ''));
    }
}
