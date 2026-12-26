<?php

namespace App\Modules\Pricing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Pricing\Models\Promotion;
use App\Modules\Pricing\Models\RateCardVersion;
use App\Modules\Pricing\Models\RateRule;
use App\Modules\Pricing\Models\RateSurcharge;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Shipments\Models\ServiceType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Lang;

/**
 * Chargeable weight and the price of a shipment. Every line is rounded to the
 * currency's smallest unit before it is added, so the lines always sum to the total.
 */
class Quoter
{
    private const STEP = '0.500';

    /**
     * @param  list<array{weight: string, length?: ?string, width?: ?string, height?: ?string}>  $pieces
     * @param  array{declared_value?: ?string, insured?: bool, cod_amount?: ?string, discount?: ?string, freight?: ?string, promo_code?: ?string}  $terms  amounts in $currency
     * @param  RateCardVersion|null  $only  try this version, published or not, instead of the ones in use
     */
    public function quote(PriceBook $book, ServiceType $service, Route $route, array $pieces, array $terms, string $currency, ?int $merchantId = null, ?RateCardVersion $only = null): Quote
    {
        $given = fn (string $key) => ($terms[$key] ?? null) !== null && $terms[$key] !== '' ? (string) $terms[$key] : null;
        $versions = $only ? [$only] : $book->versionsFor($merchantId, $currency);
        $version = $versions[0] ?? null;
        $rule = null;

        foreach ($versions as $candidate) {
            if ($rule = $book->rule($candidate, $service->id, $route)) {
                $version = $candidate;
                break;
            }
        }

        [$actual, $volume, $chargeable] = $this->weights($service, $pieces, $version->weight_step ?? self::STEP);
        $factor = $version ? $book->factor($version->card->currency, $currency) : BigDecimal::one();
        $round = fn (BigDecimal|string $amount) => self::round($amount, $currency);

        if ($given('freight') !== null) {
            $freight = $round($given('freight'));
        } else {
            $freight = $rule ? $round($this->freight($rule, $service, $chargeable, count($pieces), $route)->multipliedBy($factor))
                : throw new NoRate(__('There is no :scope price for :service on this route. Add one under Prices, or type a freight price.', ['scope' => __($route->scope()), 'service' => $service->name]));
        }

        $lines = [['kind' => 'freight', 'description' => $service->name, 'amount' => $freight, 'taxable' => true]];
        $add = function (string $kind, string $description, Money $amount, bool $taxable = true) use (&$lines) {
            if (! $amount->isZero()) {
                $lines[] = compact('kind', 'description', 'amount', 'taxable');
            }
        };

        $due = ['cod' => $given('cod_amount') ?? '0', 'insurance' => ($terms['insured'] ?? false) ? $given('declared_value') ?? '0' : '0'];

        foreach (['fuel', 'remote', 'other', 'cod', 'insurance'] as $kind) {
            foreach ($version->surcharges ?? [] as $s) {
                if ($s->kind === $kind && $book->applies($s, $service->id, $route) && (! isset($due[$kind]) || BigDecimal::of($due[$kind])->isPositive())) {
                    $add($kind, $this->label($s), $round($this->surcharge($s, $freight, $chargeable, $due['cod'], $given('declared_value') ?? '0', $factor)), $s->is_taxable);
                }
            }
        }

        // By reference: the lines grow between the times it is called.
        $sum = function (bool $taxable = false) use (&$lines, $currency) {
            return array_reduce($lines, fn (Money $total, array $line) => $taxable && ! $line['taxable'] ? $total : $total->plus($line['amount']), Money::zero($currency));
        };
        $before = $sum();
        $taxable = $sum(true);
        [$promotion, $off] = $this->promotion($book, $service, $merchantId, $given('promo_code'), $freight, $before, $currency);

        if ($promotion) {
            $add('promotion', $promotion->name, Money::zero($currency)->minus($off));
        }

        if ($given('discount') !== null) {
            $discount = $round($given('discount'));

            if ($sum()->minus($discount)->isNegative()) {
                throw new DomainRuleViolation(__('The discount is higher than the charges.'));
            }

            $add('discount', 'Discount', Money::zero($currency)->minus($discount));
        }

        // A discount lowers taxed and untaxed lines in proportion.
        $base = $before->isZero() ? BigDecimal::zero() : BigDecimal::of($sum()->amount())->multipliedBy($taxable->amount())->dividedBy($before->amount(), 8, RoundingMode::HalfUp);

        foreach ($this->taxes($book, $route->scope(), $route->to['country'], $base, $currency) as [$name, $amount]) {
            $add('tax', $name, $amount, false);
        }

        return new Quote((string) $actual->toScale(3, RoundingMode::HalfUp), (string) $volume->toScale(3, RoundingMode::HalfUp), (string) $chargeable,
            array_map(fn (array $l) => ['kind' => $l['kind'], 'description' => $l['description'], 'amount' => $l['amount']], $lines), $sum(),
            $version?->id, $promotion?->id, $version && $version->card->currency !== $currency ? (string) $factor : null, $rule);
    }

    /**
     * What a return costs on the price list the shipment was booked with, before tax.
     *
     * @param  array{freight: string, weight: string, cod: string, value: string}  $of
     */
    public function returnCharge(PriceBook $book, RateCardVersion $version, int $serviceId, Route $route, array $of, string $currency): Money
    {
        $total = Money::zero($currency);

        foreach ($version->surcharges as $s) {
            if ($s->kind === 'return' && $book->applies($s, $serviceId, $route)) {
                $total = $total->plus(self::round($this->surcharge($s, Money::of($of['freight'], $currency), BigDecimal::of($of['weight']), $of['cod'], $of['value'], $book->factor($version->card->currency, $currency)), $currency));
            }
        }

        return $total;
    }

    /** @return list<array{0: string, 1: Money}> name and amount of each tax on this sum */
    public function taxes(PriceBook $book, string $scope, string $country, BigDecimal|string $base, string $currency): array
    {
        return $book->taxes->filter(fn (TaxRate $t) => $t->covers($scope, $country, $book->day))
            ->map(fn (TaxRate $t) => [$t->name.' '.self::plain($t->percent).'%', self::round(BigDecimal::of($base)->multipliedBy($t->percent)->dividedBy(100, 8, RoundingMode::HalfUp), $currency)])->values()->all();
    }

    public static function round(BigDecimal|string $amount, string $currency): Money
    {
        return Money::of(BigDecimal::of($amount)->toScale(Money::minorDigits($currency), RoundingMode::HalfUp), $currency);
    }

    /** A charge as the reader calls it: "Fuel surcharge 7.5%" is one text and a number. */
    public static function describe(string $charge): string
    {
        return preg_match('/^(.+) ([\d.]+%)$/', $charge, $m) ? self::known($m[1]).' '.$m[2] : self::known($charge);
    }

    /** Names a company gave are its own words and have no translation. */
    private static function known(string $text): string
    {
        return Lang::has($text) ? __($text) : $text;
    }

    public static function plain(string $number): string
    {
        return (string) BigDecimal::of($number)->strippedOfTrailingZeros();
    }

    /**
     * @param  list<array{weight: string, length?: ?string, width?: ?string, height?: ?string}>  $pieces
     * @return array{0: BigDecimal, 1: BigDecimal, 2: BigDecimal} actual, volumetric, chargeable
     */
    private function weights(ServiceType $service, array $pieces, string $step): array
    {
        $actual = $volume = BigDecimal::zero();

        foreach ($pieces as $piece) {
            $actual = $actual->plus($piece['weight']);

            if (($piece['length'] ?? null) !== null) {
                $volume = $volume->plus(BigDecimal::of($piece['length'])->multipliedBy($piece['width'])->multipliedBy($piece['height'])->dividedBy($service->volumetric_divisor, 3, RoundingMode::HalfUp));
            }
        }

        $heavier = $actual->isGreaterThan($volume) ? $actual : $volume;

        return [$actual, $volume, $heavier->dividedBy($step, 0, RoundingMode::Up)->multipliedBy($step)->toScale(3)];
    }

    private function freight(RateRule $rule, ServiceType $service, BigDecimal $weight, int $pieces, Route $route): BigDecimal
    {
        $price = $this->slab($rule, $service, $weight);

        if ($rule->per_km !== null && ! BigDecimal::of($rule->per_km)->isZero()) {
            if ($route->km === null) {
                throw new NoRate(__('The price of :service depends on the distance, and the position of a branch or of the receiver is not known. Add it, or type a freight price.', ['service' => $service->name]));
            }

            $far = BigDecimal::of($route->km)->minus($rule->free_km ?? '0');
            $price = $far->isPositive() ? $price->plus($far->multipliedBy($rule->per_km)) : $price;
        }

        if ($rule->extra_piece !== null) {
            $price = $price->plus(BigDecimal::of($rule->extra_piece)->multipliedBy($pieces - 1));
        }

        return $rule->minimum !== null && $price->isLessThan($rule->minimum) ? BigDecimal::of($rule->minimum) : $price;
    }

    private function slab(RateRule $rule, ServiceType $service, BigDecimal $weight): BigDecimal
    {
        $below = BigDecimal::zero();

        foreach ($rule->slabs as $slab) {
            if ($slab->weight_to === null) {
                $extra = $weight->minus($below);
                $units = $slab->step === null ? $extra : $extra->dividedBy($slab->step, 0, RoundingMode::Up);

                return BigDecimal::of($slab->amount)->plus($units->multipliedBy($slab->per_step ?? '0'));
            }

            if ($weight->isLessThanOrEqualTo($slab->weight_to)) {
                return BigDecimal::of($slab->amount);
            }

            $below = BigDecimal::of($slab->weight_to);
        }

        throw new NoRate(__('There is no price for :service at :weight kg. Add one under Prices, or type a freight price.', ['service' => $service->name, 'weight' => self::plain((string) $weight)]));
    }

    /** Percentages are of amounts in the shipment's currency; fixed values and limits are in the price list's and are converted. */
    private function surcharge(RateSurcharge $s, Money $freight, BigDecimal $weight, string $cod, string $value, BigDecimal $factor): BigDecimal
    {
        $percent = fn (string $of) => BigDecimal::of($of)->multipliedBy($s->value)->dividedBy(100, 12, RoundingMode::HalfUp);
        $amount = match ($s->basis) {
            'freight' => $percent($freight->amount()),
            'cod' => $percent($cod),
            'value' => $percent($value),
            'kg' => $weight->multipliedBy($s->value)->multipliedBy($factor),
            default => BigDecimal::of($s->value)->multipliedBy($factor),
        };

        if ($s->minimum !== null && $amount->isLessThan($low = $factor->multipliedBy($s->minimum))) {
            $amount = $low;
        }

        return $s->maximum !== null && $amount->isGreaterThan($high = $factor->multipliedBy($s->maximum)) ? $high : $amount;
    }

    private function label(RateSurcharge $s): string
    {
        return $s->isPercent() && $s->kind !== 'cod' ? $s->name.' '.self::plain($s->value).'%' : $s->name;
    }

    /**
     * The best promotion for the customer, never more than the freight.
     *
     * @return array{0: Promotion|null, 1: Money}
     */
    private function promotion(PriceBook $book, ServiceType $service, ?int $merchantId, ?string $code, Money $freight, Money $charges, string $currency): array
    {
        $best = [null, Money::zero($currency)];

        foreach ($book->promotions($service->id, $merchantId, $code) as $p) {
            $factor = $book->factor($p->currency ?? $book->tenant->currency, $currency);

            if ($p->minimum_order !== null && BigDecimal::of($charges->amount())->isLessThan($factor->multipliedBy($p->minimum_order))) {
                if ($code !== null) {
                    throw new DomainRuleViolation(__('The code ":code" needs charges of at least :amount.', ['code' => $code, 'amount' => self::round($factor->multipliedBy($p->minimum_order), $currency)->format()]));
                }

                continue;
            }

            $off = $p->kind === 'percent' ? BigDecimal::of($freight->amount())->multipliedBy($p->value)->dividedBy(100, 12, RoundingMode::HalfUp) : $factor->multipliedBy($p->value);
            $off = $p->maximum !== null && $off->isGreaterThan($factor->multipliedBy($p->maximum)) ? $factor->multipliedBy($p->maximum) : $off;
            $off = self::round($off->isGreaterThan($freight->amount()) ? $freight->amount() : $off, $currency);

            if (! $off->minus($best[1])->isNegative() && ! $off->isZero()) {
                $best = [$p, $off];
            }
        }

        return $best;
    }
}
