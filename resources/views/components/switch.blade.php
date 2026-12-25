@aware(['scope' => null])
@props(['name', 'label', 'checked' => false, 'hint' => null])
@php
    $key = trim(str_replace(['[', ']'], ['.', ''], $name), '.');
    $id = Str::slug(($scope ? $scope.'-' : '').str_replace('.', '-', $key));
    $mine = ($scope === null && old('_token')) || ($scope !== null && old('_scope') === $scope);
    $on = $mine ? (bool) old($key) : $checked;
@endphp
<div class="form-check form-switch mb-3">
    <input class="form-check-input" type="checkbox" role="switch" id="{{ $id }}" name="{{ $name }}" value="1" @checked($on) @if ($hint) aria-describedby="{{ $id }}-hint" @endif {{ $attributes }}>
    <label class="form-check-label" for="{{ $id }}">{{ __($label) }}</label>
    @if ($hint)<div class="form-text" id="{{ $id }}-hint">{{ __($hint) }}</div>@endif
</div>
