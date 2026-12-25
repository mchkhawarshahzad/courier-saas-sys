@aware(['scope' => null])
@props(['name', 'label', 'type' => 'text', 'value' => null, 'hint' => null, 'options' => null, 'optional' => false, 'id' => null, 'prepend' => null, 'append' => null, 'placeholderOption' => null])
@php
    $key = trim(str_replace(['[', ']'], ['.', ''], $name), '.');
    $id ??= Str::slug(($scope ? $scope.'-' : '').str_replace('.', '-', $key));
    $mine = $scope === null || old('_scope') === $scope;
    $error = $mine ? $errors->first($key) : null;
    $current = $type === 'password' ? null : ($mine ? old($key, $value) : $value);
    $described = trim(($hint ? "$id-hint " : '').($error ? "$id-error" : ''));
    $common = $attributes->merge([
        'id' => $id, 'name' => $name,
        'class' => ($options !== null ? 'form-select' : 'form-control').($type === 'color' ? ' form-control-color' : '').($error ? ' is-invalid' : ''),
        'aria-describedby' => $described ?: null, 'aria-invalid' => $error ? 'true' : null, 'required' => ! $optional,
    ]);
@endphp
<div class="mb-3">
    <label class="form-label" for="{{ $id }}">{{ __($label) }}@if ($optional) <span class="optional">({{ __('optional') }})</span>@endif</label>
    @if ($options !== null)
        <select {{ $common }}>
            @if ($placeholderOption !== null)<option value="">{{ __($placeholderOption) }}</option>@endif
            @foreach ($options as $k => $text)
                <option value="{{ $k }}" @selected((string) $current === (string) $k)>{{ $text }}</option>
            @endforeach
        </select>
    @elseif ($type === 'textarea')
        <textarea rows="3" {{ $common }}>{{ $current }}</textarea>
    @elseif ($prepend || $append)
        <div class="input-group">
            @if ($prepend)<span class="input-group-text">{{ $prepend }}</span>@endif
            <input type="{{ $type }}" value="{{ $current }}" {{ $common }}>
            @if ($append)<span class="input-group-text">{{ $append }}</span>@endif
        </div>
    @else
        <input type="{{ $type }}" value="{{ $current }}" {{ $common }}>
    @endif
    @if ($hint)<div class="form-text" id="{{ $id }}-hint">{{ __($hint) }}</div>@endif
    @if ($error)<div class="invalid-feedback" id="{{ $id }}-error">{{ $error }}</div>@endif
</div>
