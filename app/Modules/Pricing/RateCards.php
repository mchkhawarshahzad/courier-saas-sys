<?php

namespace App\Modules\Pricing;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Actor;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\PriceZone;
use App\Modules\Pricing\Models\RateCard;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\RateRule;
use App\Modules\Pricing\Models\RateSurcharge;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Price lists and their versions. Only a draft can change; a published version is replaced by the next one. */
class RateCards
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    public function create(string $name, string $currency, ?Merchant $merchant = null, ?RateCardVersion $copy = null): RateCard
    {
        return DB::transaction(function () use ($name, $currency, $merchant, $copy) {
            if ($currency !== $this->context->tenantOrFail()->currency && ! ExchangeRate::query()->where('currency', $currency)->exists()) {
                throw new DomainRuleViolation(__('Add an exchange rate for :currency first.', ['currency' => $currency]));
            }

            if (RateCard::query()->where('is_active', true)->where('merchant_id', $merchant?->id)->where('currency', $currency)->lockForUpdate()->exists()) {
                throw new DomainRuleViolation($merchant ? __(':name already has a contract in :currency.', ['name' => $merchant->business_name, 'currency' => $currency]) : __('The company already has a price list in :currency.', ['currency' => $currency]));
            }

            $card = RateCard::create(['name' => $name, 'currency' => $currency, 'merchant_id' => $merchant?->id]);
            $draft = $card->versions()->create(['version' => 1, 'weight_step' => $copy->weight_step ?? '0.500', 'created_by' => Actor::current()?->id]);

            if ($copy) {
                $this->copy($copy, $draft);
            }

            $this->audit->record('rate_card.created', "Created the price list {$name}", $card, [], ['currency' => $currency, 'merchant' => $merchant?->business_name]);

            return $card;
        });
    }

    public function setActive(RateCard $card, bool $active): void
    {
        DB::transaction(function () use ($card, $active) {
            if ($active && RateCard::query()->where('is_active', true)->where('merchant_id', $card->merchant_id)->where('currency', $card->currency)->whereKeyNot($card->id)->lockForUpdate()->exists()) {
                throw new DomainRuleViolation(__('Another price list is in use for the same customer and currency.'));
            }

            $card->update(['is_active' => $active]);
            $this->audit->recordChanges('rate_card.updated', ($active ? 'Used' : 'Stopped using')." the price list {$card->name}", $card);
        });
    }

    /** The draft, or a new one that starts as a copy of the newest published version. */
    public function draft(RateCard $card): RateCardVersion
    {
        return DB::transaction(function () use ($card) {
            RateCard::query()->lockForUpdate()->findOrFail($card->id);

            if ($draft = $card->versions()->where('status', 'draft')->first()) {
                return $draft;
            }

            /** @var RateCardVersion $last */
            $last = $card->versions()->firstOrFail();
            $draft = $card->versions()->create(['version' => $last->version + 1, 'weight_step' => $last->weight_step, 'created_by' => Actor::current()?->id]);
            $this->copy($last, $draft);

            return $draft;
        });
    }

    /**
     * @param  array{weight_step: string, note?: ?string, rules: list<array<string, mixed>>, surcharges: list<array<string, mixed>>}  $data
     */
    public function save(RateCardVersion $version, array $data): void
    {
        DB::transaction(function () use ($version, $data) {
            $draft = $this->locked($version);
            $draft->update(['weight_step' => $data['weight_step'], 'note' => $data['note'] ?? null]);
            $this->clear($draft);
            $services = ServiceType::query()->pluck('id', 'ulid');
            $zones = PriceZone::query()->pluck('id', 'ulid');
            $zone = fn (?string $ulid) => blank($ulid) ? null : ($zones[$ulid] ?? throw new DomainRuleViolation(__('Choose an area from the list.')));

            foreach ($data['rules'] as $i => $rule) {
                $row = [
                    'position' => $i + 1, 'service_type_id' => $services[$rule['service']] ?? throw new DomainRuleViolation(__('Choose a service that is in use.')), 'scope' => ($rule['scope'] ?? null) ?: null,
                    ...collect(['free_km', 'per_km', 'extra_piece', 'minimum'])->mapWithKeys(fn ($k) => [$k => filled($rule[$k] ?? null) ? $rule[$k] : null])->all(),
                ];

                foreach (['from', 'to'] as $side) {
                    $kind = $rule["{$side}_kind"] ?? 'any';
                    $row["{$side}_kind"] = $kind;
                    $row["{$side}_country"] = in_array($kind, ['country', 'city'], true) ? $rule["{$side}_country"] ?? null : null;
                    $row["{$side}_city"] = $kind === 'city' ? trim((string) ($rule["{$side}_city"] ?? '')) : null;
                    $row["{$side}_zone_id"] = $kind === 'zone' ? $zone($rule["{$side}_zone"] ?? null) : null;

                    if (($kind === 'zone' && $row["{$side}_zone_id"] === null) || ($kind === 'city' && blank($row["{$side}_city"])) || (in_array($kind, ['country', 'city'], true) && blank($row["{$side}_country"]))) {
                        throw new DomainRuleViolation(__('Price :n: name the place.', ['n' => $i + 1]));
                    }
                }

                /** @var RateRule $saved */
                $saved = $draft->rules()->create($row);

                foreach ($this->slabs($rule['slabs'] ?? [], $i + 1) as $slab) {
                    $saved->slabs()->create($slab);
                }
            }

            foreach ($data['surcharges'] as $i => $s) {
                if ($s['kind'] === 'remote' && blank($s['zone'] ?? null)) {
                    throw new DomainRuleViolation(__('Choose the area that counts as remote.'));
                }

                $draft->surcharges()->create([
                    'position' => $i + 1, 'kind' => $s['kind'], 'name' => $s['name'], 'basis' => $s['basis'], 'value' => $s['value'],
                    'minimum' => filled($s['minimum'] ?? null) ? $s['minimum'] : null, 'maximum' => filled($s['maximum'] ?? null) ? $s['maximum'] : null,
                    'price_zone_id' => $zone($s['zone'] ?? null), 'service_type_id' => filled($s['service'] ?? null) ? $services[$s['service']] ?? null : null, 'is_taxable' => (bool) ($s['is_taxable'] ?? true),
                ]);
            }

            $version->refresh()->unsetRelations();
            $this->audit->record('rate_card.draft_saved', "Saved version {$draft->version} of the price list {$draft->card->name}", $draft->card, [], ['rules' => count($data['rules']), 'surcharges' => count($data['surcharges'])]);
        });
    }

    /** Puts a draft in force from a day on. The version before it ends the day before. */
    public function publish(RateCardVersion $version, ?User $by, string $from): void
    {
        DB::transaction(function () use ($version, $by, $from) {
            $draft = $this->locked($version);
            $today = now($this->context->tenantOrFail()->timezone)->toDateString();

            if ($from < $today) {
                throw new DomainRuleViolation(__('A price list can start today or later.'));
            }

            if ($draft->rules()->doesntExist()) {
                throw new DomainRuleViolation(__('Add a price before you publish.'));
            }

            $others = RateCardVersion::query()->where('rate_card_id', $draft->rate_card_id)->where('status', 'published')->get();

            if ($others->contains(fn (RateCardVersion $v) => $v->effective_from !== null && $v->effective_from->toDateString() > $from)) {
                throw new DomainRuleViolation(__('A version that starts later is already planned. Choose a day after it.'));
            }

            foreach ($others as $other) {
                if ($other->effective_to === null || $other->effective_to->toDateString() >= $from) {
                    // One that started the same day never applies again.
                    $other->update(['effective_to' => date('Y-m-d', (int) strtotime("{$from} -1 day"))]);
                }
            }

            $draft->update(['status' => 'published', 'effective_from' => $from, 'published_by' => $by?->id, 'published_at' => now()]);
            $version->refresh();
            $this->audit->record('rate_card.published', "Published version {$draft->version} of the price list {$draft->card->name}", $draft->card, [], ['from' => $from]);
        });
    }

    public function discard(RateCardVersion $version): void
    {
        DB::transaction(function () use ($version) {
            $draft = $this->locked($version);

            if (RateCardVersion::query()->where('rate_card_id', $draft->rate_card_id)->count() === 1) {
                throw new DomainRuleViolation(__('This is the only version of the price list. Change it, or stop using the list.'));
            }

            $this->clear($draft);
            $draft->delete();
            $this->audit->record('rate_card.draft_deleted', "Deleted the draft of the price list {$draft->card->name}", $draft->card);
        });
    }

    /**
     * What recent shipments would cost with this version, next to what they cost.
     *
     * @return list<array{shipment: Shipment, new: Quote|null, problem: ?string}>
     */
    public function tryOut(RateCardVersion $version, Quoter $quoter, int $count = 25): array
    {
        $version->loadMissing('card', 'rules.slabs', 'surcharges');
        $book = app(PriceBook::class);
        $shipments = Shipment::query()->with('service', 'charges', 'pieces', 'origin', 'destination')->whereNull('parent_id')
            ->when($version->card->merchant_id, fn ($q, $id) => $q->where('merchant_id', $id))->latest('id')->limit($count)->get();

        return $shipments->map(function (Shipment $s) use ($version, $quoter, $book) {
            $terms = ['cod_amount' => $s->cod_amount, 'insured' => $s->is_insured, 'declared_value' => $s->declared_value];

            try {
                return ['shipment' => $s, 'new' => $quoter->quote($book, $s->service, Distance::route($s), $s->pieces->map->only(['weight', 'length', 'width', 'height'])->values()->all(), $terms, $s->currency, $s->merchant_id, $version), 'problem' => null];
            } catch (DomainRuleViolation $e) {
                return ['shipment' => $s, 'new' => null, 'problem' => $e->getMessage()];
            }
        })->all();
    }

    private function locked(RateCardVersion $version): RateCardVersion
    {
        $locked = RateCardVersion::query()->with('card')->lockForUpdate()->findOrFail($version->id);

        return $locked->status === 'draft' ? $locked : throw new DomainRuleViolation(__('This version is published. Change it in a new draft.'));
    }

    private function clear(RateCardVersion $draft): void
    {
        $draft->rules()->each(function (RateRule $rule) {
            $rule->slabs()->delete();
            $rule->delete();
        });
        $draft->surcharges()->delete();
    }

    private function copy(RateCardVersion $from, RateCardVersion $to): void
    {
        foreach ($from->rules()->with('slabs')->get() as $rule) {
            /** @var RateRule $new */
            $new = $to->rules()->create($rule->makeHidden('slabs')->only(['position', 'service_type_id', 'scope', 'from_kind', 'from_country', 'from_city', 'from_zone_id', 'to_kind', 'to_country', 'to_city', 'to_zone_id', 'free_km', 'per_km', 'extra_piece', 'minimum']));

            foreach ($rule->slabs as $slab) {
                $new->slabs()->create($slab->only(['weight_to', 'amount', 'step', 'per_step']));
            }
        }

        $from->surcharges()->each(fn (RateSurcharge $s) => $to->surcharges()->create($s->only(['position', 'kind', 'name', 'basis', 'value', 'minimum', 'maximum', 'price_zone_id', 'service_type_id', 'is_taxable'])));
    }

    /**
     * @param  array<array-key, array{weight_to?: ?string, amount: string, step?: ?string, per_step?: ?string}>  $slabs
     * @return list<array{weight_to: ?string, amount: string, step: ?string, per_step: ?string}>
     */
    private function slabs(array $slabs, int $n): array
    {
        $rows = array_map(fn ($s) => ['weight_to' => filled($s['weight_to'] ?? null) ? $s['weight_to'] : null, 'amount' => $s['amount'], 'step' => filled($s['step'] ?? null) ? $s['step'] : null, 'per_step' => filled($s['per_step'] ?? null) ? $s['per_step'] : null], array_values($slabs));
        $weights = array_map(fn ($s) => (string) BigDecimal::of($s['weight_to'])->toScale(3), array_filter($rows, fn ($s) => $s['weight_to'] !== null));

        return match (true) {
            $rows === [] => throw new DomainRuleViolation(__('Price :n: add at least one weight.', ['n' => $n])),
            count($rows) - count($weights) > 1 => throw new DomainRuleViolation(__('Price :n: only one row can be without an upper weight.', ['n' => $n])),
            count(array_unique($weights)) !== count($weights) => throw new DomainRuleViolation(__('Price :n: two rows have the same weight.', ['n' => $n])),
            (bool) array_filter($rows, fn ($s) => $s['weight_to'] !== null && ($s['per_step'] !== null || $s['step'] !== null)) => throw new DomainRuleViolation(__('Price :n: a price for extra weight belongs to the row without an upper weight.', ['n' => $n])),
            default => $rows,
        };
    }
}
