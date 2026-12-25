<?php

namespace App\Modules\Pricing;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\ShippingSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Chargeable weight and the price of a shipment. Every line is rounded to the
 * currency's smallest unit before it is added, so the lines always sum to the total.
 */
class Quoter
{
    /**
     * @param  list<array{weight: string, length?: ?string, width?: ?string, height?: ?string}>  $pieces
     * @param  Collection<int, BasicRate>  $rates  this company's rates in $currency
     * @param  array{declared_value?: ?string, insured?: bool, cod_amount?: ?string, discount?: ?string, freight?: ?string}  $terms
     */
    public function quote(ServiceType $service, string $scope, array $pieces, array $terms, ShippingSettings $settings, Collection $rates, string $currency): Quote
    {
        $actual = $volume = BigDecimal::zero();

        foreach ($pieces as $piece) {
            $actual = $actual->plus($piece['weight']);

            if (($piece['length'] ?? null) !== null) {
                $volume = $volume->plus(BigDecimal::of($piece['length'])->multipliedBy($piece['width'])->multipliedBy($piece['height'])
                    ->dividedBy($service->volumetric_divisor, 3, RoundingMode::HalfUp));
            }
        }

        $step = BigDecimal::of($settings->weight_step);
        $heavier = $actual->isGreaterThan($volume) ? $actual : $volume;
        $chargeable = $heavier->dividedBy($step, 0, RoundingMode::Up)->multipliedBy($step)->toScale(3);

        $round = fn (BigDecimal|string $amount) => Money::of(
            BigDecimal::of($amount)->toScale(Money::minorDigits($currency), RoundingMode::HalfUp), $currency
        );
        $percent = fn (string $of, string $rate) => $round(BigDecimal::of($of)->multipliedBy($rate)->dividedBy(100, 8, RoundingMode::HalfUp));
        $given = fn (string $key) => ($terms[$key] ?? null) !== null && $terms[$key] !== '' ? (string) $terms[$key] : null;

        $freight = $given('freight') !== null ? $round($given('freight')) : $round($this->freight($rates, $service, $scope, $chargeable));
        $lines = [['kind' => 'freight', 'description' => $service->name, 'amount' => $freight]];
        $add = function (string $kind, string $description, Money $amount) use (&$lines) {
            if (! $amount->isZero()) {
                $lines[] = compact('kind', 'description', 'amount');
            }
        };
        $label = fn (string $name, string $rate) => $name.' '.BigDecimal::of($rate)->strippedOfTrailingZeros().'%';

        $add('fuel', $label('Fuel surcharge', $settings->fuel_percent), $percent($freight->amount(), $settings->fuel_percent));

        if ($given('cod_amount') !== null && BigDecimal::of($given('cod_amount'))->isPositive()) {
            $fee = $percent($given('cod_amount'), $settings->cod_fee_percent);
            $minimum = $round($settings->cod_fee_minimum);
            $add('cod', 'Cash on delivery fee', $fee->minus($minimum)->isNegative() ? $minimum : $fee);
        }

        if ($terms['insured'] ?? false) {
            $add('insurance', $label('Insurance', $settings->insurance_percent), $percent($given('declared_value') ?? '0', $settings->insurance_percent));
        }

        // By reference: the lines grow between the two times it is called.
        $sum = function () use (&$lines, $currency) {
            return array_reduce($lines, fn (Money $total, array $line) => $total->plus($line['amount']), Money::zero($currency));
        };

        if ($given('discount') !== null) {
            $discount = $round($given('discount'));

            if ($sum()->minus($discount)->isNegative()) {
                throw new DomainRuleViolation(__('The discount is higher than the charges.'));
            }

            $add('discount', 'Discount', Money::zero($currency)->minus($discount));
        }

        $add('tax', $label($settings->tax_name, $settings->tax_percent), $percent($sum()->amount(), $settings->tax_percent));

        return new Quote((string) $actual->toScale(3, RoundingMode::HalfUp), (string) $volume->toScale(3, RoundingMode::HalfUp), (string) $chargeable, $lines, $sum());
    }

    /** A charge as the reader calls it: "Fuel surcharge 7.5%" is one text and a number. The tax keeps the company's own name. */
    public static function describe(string $charge): string
    {
        return preg_match('/^(Fuel surcharge|Insurance) ([\d.]+%)$/', $charge, $m) ? __($m[1]).' '.$m[2] : (str_ends_with($charge, '%') ? $charge : __($charge));
    }

    /** @param  Collection<int, BasicRate>  $rates */
    private function freight(Collection $rates, ServiceType $service, string $scope, BigDecimal $weight): BigDecimal
    {
        $slabs = $rates->where('service_type_id', $service->id)->where('scope', $scope)
            ->sort(fn ($a, $b) => $a->weight_to === null ? 1 : ($b->weight_to === null ? -1 : BigDecimal::of($a->weight_to)->compareTo($b->weight_to)))->values();
        $below = BigDecimal::zero();

        foreach ($slabs as $slab) {
            if ($slab->weight_to === null) {
                $extra = $weight->minus($below);

                return BigDecimal::of($slab->amount)->plus($extra->multipliedBy($slab->per_extra_kg ?? '0'));
            }

            if ($weight->isLessThanOrEqualTo($slab->weight_to)) {
                return BigDecimal::of($slab->amount);
            }

            $below = BigDecimal::of($slab->weight_to);
        }

        throw new NoRate(__('There is no :scope rate for :service at :weight kg. Add one under Services and rates, or type a freight price.', [
            'scope' => __($scope), 'service' => $service->name, 'weight' => (string) $weight->strippedOfTrailingZeros(),
        ]));
    }
}
