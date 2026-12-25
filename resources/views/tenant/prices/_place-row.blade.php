@php $e = $errors->first("places.$i.country") ?: ($errors->first("places.$i.city") ?: $errors->first("places.$i.postal_prefix")); @endphp
<div class="row g-2 mb-2 align-items-end" data-row>
    <div class="col-sm-4"><label class="form-label" for="pl-{{ $i }}-country">{{ __('Country') }}</label><select class="form-select" id="pl-{{ $i }}-country" name="places[{{ $i }}][country]">@foreach ($countries as $k => $l)<option value="{{ $k }}" @selected(($row['country'] ?? $country) === $k)>{{ $l }}</option>@endforeach</select></div>
    <div class="col-sm-4"><label class="form-label" for="pl-{{ $i }}-city">{{ __('City') }}</label><input class="form-control" id="pl-{{ $i }}-city" name="places[{{ $i }}][city]" value="{{ $row['city'] ?? '' }}" placeholder="{{ __('All') }}"></div>
    <div class="col"><label class="form-label" for="pl-{{ $i }}-post">{{ __('Postcode starts') }}</label><input class="form-control" id="pl-{{ $i }}-post" name="places[{{ $i }}][postal_prefix]" value="{{ $row['postal_prefix'] ?? '' }}" placeholder="{{ __('All') }}"></div>
    <div class="col-auto"><button type="button" class="btn btn-icon" data-row-remove aria-label="{{ __('Remove this place') }}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    @if ($e)<div class="invalid-feedback d-block">{{ $e }}</div>@endif
</div>
