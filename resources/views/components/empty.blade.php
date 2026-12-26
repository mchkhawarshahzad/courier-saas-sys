@props(['icon' => 'inbox', 'title'])
<div class="empty"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i><h3>{{ $title }}</h3>{{ $slot }}</div>
