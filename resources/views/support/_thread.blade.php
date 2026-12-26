{{-- $staff: colleagues also see notes and what happened inside the company. --}}
@php $lines = $t->messages->map(fn ($m) => [$m->created_at, 0, $m])->concat($t->events->map(fn ($e) => [$e->created_at, 1, $e]))->sortBy(fn ($l) => $l[0]->timestamp * 2 + $l[1])->values(); @endphp
<ol class="thread">@foreach ($lines as [$at, $kind, $x])
    @if ($kind === 1)<li class="changed">{{ $x->text() }}@if ($staff && $x->user), {{ $x->user->name }}@endif · @time($at)</li>
    @else<li @class(['said', 'ours' => $x->is_staff && ! $x->is_internal, 'inside' => $x->is_internal])><div class="said-head"><strong>{{ $x->author }}</strong><span class="soft small">@if ($x->is_internal)<i class="bi bi-lock" aria-hidden="true"></i> {{ __('Only for colleagues') }} · @endif @time($at)</span></div><div class="said-text" dir="auto">{{ $x->body }}</div>
        @foreach ($x->files as $f)<div><a href="{{ $file($f) }}"><i class="bi bi-paperclip" aria-hidden="true"></i> {{ $f->file->original_name }}</a></div>@endforeach</li>@endif
@endforeach</ol>
