@php $e = $errors->first("slabs.$i.weight_to") ?: ($errors->first("slabs.$i.amount") ?: $errors->first("slabs.$i.per_extra_kg")); $mine = old('_scope') === $scope; $plain = fn ($v) => $v === null || $v === '' ? '' : (str_contains($v, '.') ? rtrim(rtrim($v, '0'), '.') : $v); @endphp
<div class="row g-2 mb-2 align-items-end" data-row>
    <div class="col-4"><label class="form-label" for="{{ $scope }}-{{ $i }}-w">{{ __('Up to kg') }}</label><input class="form-control num" id="{{ $scope }}-{{ $i }}-w" name="slabs[{{ $i }}][weight_to]" value="{{ $plain($row['weight_to'] ?? '') }}" inputmode="decimal" placeholder="{{ __('Above') }}"></div>
    <div class="col-3"><label class="form-label" for="{{ $scope }}-{{ $i }}-a">{{ __('Price') }}</label><input class="form-control num" id="{{ $scope }}-{{ $i }}-a" name="slabs[{{ $i }}][amount]" value="{{ $plain($row['amount'] ?? '') }}" inputmode="decimal"></div>
    <div class="col"><label class="form-label" for="{{ $scope }}-{{ $i }}-x">{{ __('Per extra kg') }}</label><input class="form-control num" id="{{ $scope }}-{{ $i }}-x" name="slabs[{{ $i }}][per_extra_kg]" value="{{ $plain($row['per_extra_kg'] ?? '') }}" inputmode="decimal"></div>
    <div class="col-auto"><button type="button" class="btn btn-icon" data-row-remove aria-label="{{ __('Remove this price') }}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    @if ($mine && $e)<div class="invalid-feedback">{{ $e }}</div>@endif
</div>
