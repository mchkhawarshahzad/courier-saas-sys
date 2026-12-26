@props(['brand', 'name' => true])
@if ($brand['logo'])
    <img class="brand-logo" src="{{ $brand['logo'] }}" alt="">
@else
    <span class="brand-tile" data-letters="{{ mb_strtoupper(mb_substr($brand['name'], 0, 1)) }}"></span>
@endif
@if ($name)<span class="name">{{ $brand['name'] }}</span>@endif
