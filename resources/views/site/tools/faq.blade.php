@php $topics = $lists->faqs()->groupBy(fn ($f) => $f->topic ?? ''); @endphp
@if ($topics->isEmpty())<p>{{ __('No questions here yet.') }}</p>@endif
<div class="w-faqs">@foreach ($topics as $topic => $faqs)@if ($topic !== '')<h2 class="h3">{{ $topic }}</h2>@endif @foreach ($faqs as $f)<details><summary>{{ $site->fill($f->question) }}</summary><div class="answer">{!! $site->fill(\App\Modules\Website\SafeHtml::rich($f->answer), true) !!}</div></details>@endforeach @endforeach</div>
