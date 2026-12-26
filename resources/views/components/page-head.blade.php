@props(['title', 'text' => null, 'back' => null, 'backLabel' => null])
@if ($back)<a class="back" href="{{ $back }}"><i class="bi bi-arrow-left" aria-hidden="true"></i>{{ $backLabel }}</a>@endif
<div class="page-head">
    <div><h1>{{ $title }}</h1>@if ($text)<p>{{ $text }}</p>@endif{{ $meta ?? '' }}</div>
    @if ($slot->isNotEmpty())<div class="actions">{{ $slot }}</div>@endif
</div>
