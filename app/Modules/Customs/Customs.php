<?php

namespace App\Modules\Customs;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Entitlements;
use App\Modules\Customs\Models\CustomsDeclaration;
use App\Modules\Customs\Models\CustomsDocument;
use App\Modules\Customs\Models\CustomsItem;
use App\Modules\Customs\Models\DutyRate;
use App\Modules\Customs\Models\RestrictedCommodity;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\PriceBook;
use App\Modules\Pricing\Quoter;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Shipments\Models\ShipmentEvent;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Shipments to another country: what is in them, whether it may go there, and what it may cost at the border. */
class Customs
{
    public const MAX_DOCUMENTS = 20;

    /** A parcel in one of these has left the branch that accepted it. */
    private const GONE = [C::Transit, C::OutForDelivery, C::Delivered];

    /** @var array<int, Collection<int, RestrictedCommodity>> by company */
    private array $rules = [];

    public function __construct(private readonly TenantContext $context, private readonly Entitlements $entitlements, private readonly TenantStorage $storage, private readonly AuditLogger $audit) {}

    public static function needed(Shipment $shipment): bool
    {
        return $shipment->sender_country !== $shipment->receiver_country;
    }

    public function allowed(): bool
    {
        return $this->entitlements->allows($this->context->tenantOrFail(), 'international');
    }

    public function assertAllowed(): void
    {
        if (! $this->allowed()) {
            throw new DomainRuleViolation(__('Shipping to other countries is not switched on for this company.'));
        }
    }

    /**
     * Refuses goods that may not go to a country.
     *
     * @param  list<array{0: string, 1: string|null}>  $goods  text and HS code
     * @return list<string> documents these goods need
     */
    public function check(string $country, array $goods): array
    {
        $documents = [];

        foreach ($this->rules() as $rule) {
            if ($rule->country !== null && $rule->country !== $country) {
                continue;
            }

            foreach ($goods as [$text, $code]) {
                if (! $rule->covers($text, $code)) {
                    continue;
                }

                if ($rule->document === null) {
                    throw new DomainRuleViolation(trim(__(':goods cannot be sent: :rule is not allowed for :place.', ['goods' => $text === '' ? $code : $text, 'rule' => $rule->title(), 'place' => $rule->place()]).' '.$rule->note));
                }

                $documents[] = $rule->document;
            }
        }

        return array_values(array_unique($documents));
    }

    /** @param  array<string, mixed>  $data  checked by CustomsRules */
    public function declare(Shipment $shipment, ?User $user, array $data): CustomsDeclaration
    {
        return DB::transaction(function () use ($shipment, $user, $data) {
            $s = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! self::needed($s)) {
                throw new DomainRuleViolation(__('This shipment stays in its country and needs no customs declaration.'));
            }

            $this->assertOpen($s);
            $this->check($s->receiver_country, array_map(fn ($i) => [$i['description'], $i['hs_code']], $data['items']));
            $net = array_reduce($data['items'], fn (string $sum, array $i) => bcadd($sum, (string) $i['weight'], 3), '0');

            if (bccomp($net, $s->actual_weight, 3) > 0) {
                throw new DomainRuleViolation(__('The goods weigh :goods kg together, but the shipment only :shipment kg.', ['goods' => $net, 'shipment' => $s->actual_weight]));
            }

            $declaration = CustomsDeclaration::query()->updateOrCreate(['shipment_id' => $s->id], [...collect($data)->except('items')->all(), 'invoice_date' => $data['invoice_date'] ?? now($this->context->tenantOrFail()->timezone)->toDateString(), 'updated_by' => $user?->id]);
            $declaration->items()->reorder()->delete();
            $declaration->items()->createMany(array_map(fn (array $i, int $n) => [...$i, 'position' => $n + 1], $data['items'], array_keys($data['items'])));
            $this->audit->record('customs.declared', "Customs declaration of {$s->tracking_no}", $s, [], ['incoterm' => $data['incoterm'], 'goods' => count($data['items']), 'value' => $declaration->load('items')->total()->format()]);

            return $declaration;
        });
    }

    public function attach(Shipment $shipment, User $user, string $name, UploadedFile $file): CustomsDocument
    {
        return DB::transaction(function () use ($shipment, $user, $name, $file) {
            $s = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($s->isClosed() || ! self::needed($s)) {
                throw new DomainRuleViolation(__('This shipment is closed and can no longer be edited.'));
            }

            if (CustomsDocument::query()->where('shipment_id', $s->id)->count() >= self::MAX_DOCUMENTS) {
                throw new DomainRuleViolation(__('A shipment can have up to :count files.', ['count' => self::MAX_DOCUMENTS]));
            }

            $this->audit->record('customs.document_added', "Added {$name} to {$s->tracking_no}", $s);

            return CustomsDocument::create(['shipment_id' => $s->id, 'name' => $name, 'stored_file_id' => $this->storage->store($file, 'customs')->id, 'uploaded_by' => $user->id]);
        });
    }

    public function detach(Shipment $shipment, CustomsDocument $document): void
    {
        DB::transaction(function () use ($shipment, $document) {
            $this->assertOpen(Shipment::query()->lockForUpdate()->findOrFail($shipment->id));
            $file = $document->file;
            $document->delete();
            $this->storage->delete($file);
            $this->audit->record('customs.document_removed', "Removed {$document->name} from {$shipment->tracking_no}", $shipment);
        });
    }

    /** @return list<string> what is missing before the parcel may leave; empty when nothing is */
    public function missing(Shipment $shipment): array
    {
        $declaration = CustomsDeclaration::query()->where('shipment_id', $shipment->id)->with('items')->first();

        if (! $declaration || $declaration->items->isEmpty()) {
            return [__('the customs declaration')];
        }

        $needs = $this->check($shipment->receiver_country, $declaration->items->map(fn (CustomsItem $i) => [$i->description, $i->hs_code])->all());

        return array_values(array_diff($needs, CustomsDocument::query()->where('shipment_id', $shipment->id)->pluck('name')->all()));
    }

    /** Called for every change of status, so no screen, scan, app or import can go around it. */
    public function assertMayLeave(Shipment $shipment, C $to): void
    {
        if (! self::needed($shipment) || ! in_array($to, self::GONE, true) || $this->hasLeft($shipment)) {
            return;
        }

        if ($missing = $this->missing($shipment)) {
            throw new DomainRuleViolation(__(':number goes to another country and cannot leave yet. Missing: :what.', ['number' => $shipment->tracking_no, 'what' => implode(', ', $missing)]));
        }
    }

    public function hasLeft(Shipment $shipment): bool
    {
        return ShipmentEvent::query()->where('shipment_id', $shipment->id)->whereIn('category', array_column(self::GONE, 'value'))->exists();
    }

    public function mayEdit(Shipment $shipment): bool
    {
        return ! $shipment->isClosed() && ! $this->hasLeft($shipment);
    }

    /**
     * An estimate from the rates the company keeps. Only customs decides what is due.
     *
     * @return array{duty: Money, tax: Money, total: Money, free: bool, unknown: list<string>, payer: string}
     */
    public function estimate(CustomsDeclaration $declaration, PriceBook $book): array
    {
        $shipment = $declaration->shipment;
        $currency = $declaration->currency;
        $rates = DutyRate::query()->where('country', $shipment->receiver_country)->get()->sortByDesc(fn (DutyRate $r) => strlen($r->hs_prefix));
        $total = BigDecimal::of($declaration->total()->amount());
        $own = $total->multipliedBy($book->factor($currency, $book->tenant->currency));
        $freight = BigDecimal::of((string) $shipment->charges()->where('kind', '!=', 'tax')->sum('amount'))->multipliedBy($book->factor($shipment->currency, $currency));
        $duty = $tax = BigDecimal::zero();
        $unknown = [];
        $free = $declaration->items->isNotEmpty();

        foreach ($declaration->items as $item) {
            $rate = $rates->first(fn (DutyRate $r) => str_starts_with($item->hs_code, $r->hs_prefix));

            if (! $rate) {
                $unknown[] = $item->hs_code;
                $free = false;

                continue;
            }

            if ($own->isLessThanOrEqualTo($rate->allowance)) {
                continue;
            }

            $free = false;
            $value = BigDecimal::of($item->value($currency)->amount());
            $base = $rate->on_freight && ! $total->isZero() ? $value->plus($freight->multipliedBy($value)->dividedBy($total, 10, RoundingMode::HalfUp)) : $value;
            $due = $base->multipliedBy($rate->duty_percent)->dividedBy(100, 10, RoundingMode::HalfUp);
            $duty = $duty->plus($due);
            $tax = $tax->plus($base->plus($due)->multipliedBy($rate->tax_percent)->dividedBy(100, 10, RoundingMode::HalfUp));
        }

        [$duty, $tax] = [Quoter::round($duty, $currency), Quoter::round($tax, $currency)];

        return ['duty' => $duty, 'tax' => $tax, 'total' => $duty->plus($tax), 'free' => $free, 'unknown' => array_values(array_unique($unknown)), 'payer' => $declaration->payer()];
    }

    private function assertOpen(Shipment $shipment): void
    {
        if (! $this->mayEdit($shipment)) {
            throw new DomainRuleViolation(__('The parcel has left with this declaration, so it can no longer be changed.'));
        }
    }

    /** @return Collection<int, RestrictedCommodity> */
    private function rules(): Collection
    {
        return $this->rules[$this->context->idOrFail()] ??= RestrictedCommodity::query()->orderByRaw('document IS NOT NULL')->orderBy('id')->get()->toBase();
    }

    /** The rules changed. */
    public function forget(): void
    {
        unset($this->rules[$this->context->idOrFail()]);
    }
}
