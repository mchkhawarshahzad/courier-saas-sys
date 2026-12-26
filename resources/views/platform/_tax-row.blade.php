@php $e = $errors->first("taxes.$i.*"); @endphp
<div class="row g-2 mb-2" data-price-row>
    <div class="col-5"><label class="visually-hidden" for="t-{{ $i }}-c">Country</label><select class="form-select" id="t-{{ $i }}-c" name="taxes[{{ $i }}][country]"><option value="*">Every other country</option>@foreach ($countries as $k => $c)<option value="{{ $k }}" @selected(($row['country'] ?? '') === $k)>{{ $c }}</option>@endforeach</select></div>
    <div class="col-3"><label class="visually-hidden" for="t-{{ $i }}-n">Name</label><input class="form-control" id="t-{{ $i }}-n" name="taxes[{{ $i }}][name]" value="{{ $row['name'] ?? '' }}" placeholder="VAT" maxlength="40"></div>
    <div class="col"><label class="visually-hidden" for="t-{{ $i }}-r">Percent</label><div class="input-group flex-nowrap"><input class="form-control num" id="t-{{ $i }}-r" name="taxes[{{ $i }}][rate]" value="{{ $row['rate'] ?? '' }}" inputmode="decimal"><span class="input-group-text">%</span></div></div>
    <div class="col-auto"><button type="button" class="btn btn-icon" data-price-remove aria-label="Remove country"><i class="bi bi-trash" aria-hidden="true"></i></button></div>
    @if ($e)<div class="invalid-feedback d-block">{{ $e }}</div>@endif
</div>
