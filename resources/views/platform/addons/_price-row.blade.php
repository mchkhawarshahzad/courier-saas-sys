@php $e = fn ($f) => $errors->first("prices.$i.$f"); @endphp
<div class="row g-2 mb-2" data-price-row>
    <div class="col-4"><label class="visually-hidden" for="p-{{ $i }}-c">Currency</label><select class="form-select" id="p-{{ $i }}-c" name="prices[{{ $i }}][currency]">@foreach (config('platform.currencies') as $c)<option @selected(($row['currency'] ?? 'USD') === $c)>{{ $c }}</option>@endforeach</select></div>
    <div class="col-4"><label class="visually-hidden" for="p-{{ $i }}-t">Paid</label><select class="form-select" id="p-{{ $i }}-t" name="prices[{{ $i }}][price_type]">@foreach (\App\Modules\Billing\Models\AddonPrice::TYPES as $k => $l)<option value="{{ $k }}" @selected(($row['price_type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></div>
    <div class="col"><label class="visually-hidden" for="p-{{ $i }}-a">Amount</label><input class="form-control num @if ($e('amount')) is-invalid @endif" id="p-{{ $i }}-a" name="prices[{{ $i }}][amount]" value="{{ $row['amount'] ?? '' }}" inputmode="decimal" placeholder="0.00">@if ($e('amount'))<div class="invalid-feedback">{{ $e('amount') }}</div>@endif</div>
    <div class="col-auto"><button type="button" class="btn btn-icon" data-price-remove aria-label="Remove price"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
</div>
