{{-- Plan, interval, currency and agreed price. The price is filled from the plan and can be changed. --}}
@props(['plans', 'plan' => null, 'interval' => 'monthly', 'currency' => null, 'amount' => null])
@php
    $prices = $plans->mapWithKeys(fn ($p) => [$p->ulid => $p->prices->mapWithKeys(fn ($x) => [$x->currency.'.'.$x->billing_interval->value => rtrim(rtrim($x->amount, '0'), '.')])]);
    $first = $plans->first();
    $plan ??= $first?->ulid;
    $default = $plans->firstWhere('ulid', $plan)?->prices->first(fn ($p) => $p->billing_interval->value === $interval && ($currency === null || $p->currency === $currency));
    $currency ??= $default?->currency ?? 'USD';
    $amount ??= $default ? $default->amount : '';
    $amount = str_contains((string) $amount, '.') ? rtrim(rtrim((string) $amount, '0'), '.') : $amount;
@endphp
<div data-plan-terms="{{ $prices->toJson() }}">
    <x-field name="plan" label="Plan" :options="$plans->pluck('name', 'ulid')" :value="$plan" />
    <div class="row gx-3">
        <div class="col-sm-4"><x-field name="interval" label="Billed" :options="['monthly' => 'Monthly', 'annual' => 'Annually']" :value="$interval" /></div>
        <div class="col-sm-4"><x-field name="currency" label="Currency" :options="array_combine(config('platform.currencies'), config('platform.currencies'))" :value="$currency" /></div>
        <div class="col-sm-4"><x-field name="amount" label="Price per period" :value="$amount" inputmode="decimal" /></div>
    </div>
</div>
