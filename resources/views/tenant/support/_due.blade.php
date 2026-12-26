@php $due = $t->due(); @endphp
@if ($due)<span @class(['text-danger fw-medium' => $due->isPast()])>{{ $t->answered_at === null ? __('Answer') : __('Solution') }} @time($due)@if ($due->isPast())<div class="small">{{ __('Late') }}</div>@endif</span>@elseif ($t->state === 'waiting')<span class="soft">{{ __('Clock stopped') }}</span>@else<span class="soft">–</span>@endif
