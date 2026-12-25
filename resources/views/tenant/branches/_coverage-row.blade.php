@php $e = $errors->first("coverage.$i.city") ?: $errors->first("coverage.$i.postal_prefix"); @endphp
<div class="row g-2 mb-2 align-items-end" data-row>
    <div class="col-sm-3"><label class="form-label" for="cov-{{ $i }}-country">{{ __('Country') }}</label><select class="form-select" id="cov-{{ $i }}-country" name="coverage[{{ $i }}][country]">@foreach ($countries as $k => $l)<option value="{{ $k }}" @selected(($row['country'] ?? $branch->country) === $k)>{{ $l }}</option>@endforeach</select></div>
    <div class="col-sm-3"><label class="form-label" for="cov-{{ $i }}-city">{{ __('City') }}</label><input class="form-control @if ($e) is-invalid @endif" id="cov-{{ $i }}-city" name="coverage[{{ $i }}][city]" value="{{ $row['city'] ?? '' }}"></div>
    <div class="col-sm-2"><label class="form-label" for="cov-{{ $i }}-post">{{ __('Postcode starts') }}</label><input class="form-control" id="cov-{{ $i }}-post" name="coverage[{{ $i }}][postal_prefix]" value="{{ $row['postal_prefix'] ?? '' }}" placeholder="{{ __('All') }}"></div>
    <div class="col d-flex gap-3 pb-2">@foreach (['pickup' => 'Pickup', 'delivery' => 'Delivery'] as $k => $l)<span class="form-check"><input class="form-check-input" type="checkbox" id="cov-{{ $i }}-{{ $k }}" name="coverage[{{ $i }}][{{ $k }}]" value="1" @checked($row === [] || ($row[$k] ?? false))><label class="form-check-label" for="cov-{{ $i }}-{{ $k }}">{{ __($l) }}</label></span>@endforeach</div>
    <div class="col-auto"><button type="button" class="btn btn-icon" data-row-remove aria-label="{{ __('Remove this area') }}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    @if ($e)<div class="invalid-feedback">{{ $e }}</div>@endif
</div>
