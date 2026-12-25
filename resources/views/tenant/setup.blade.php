<x-layouts.auth :title="__('Set up your company')" broad>
    <h1>{{ __('Set up :name', ['name' => $tenant->name]) }}</h1>
    <ol class="steps mb-4">@foreach ($steps as $key => $s)@php $done = \App\Modules\Company\SetupProgress::isDone($tenant, $key); @endphp
        <li @class(['done' => $done && $key !== $step, 'now' => $key === $step]) @if ($key === $step) aria-current="step" @endif><span class="mark">@if ($done && $key !== $step)<i class="bi bi-check" aria-hidden="true"></i>@else{{ $loop->iteration }}@endif</span><div>@if ($key === $step)<strong>{{ $s['title'] }}</strong>@else<a href="{{ route('tenant.setup', $key) }}">{{ $s['title'] }}</a>@endif<div class="soft small">{{ $s['text'] }}</div></div></li>@endforeach</ol>
    <x-form :action="route('tenant.setup.store', $step)" :files="$step === 'branding'">
        @if ($step === 'team')
            <p>{{ __('Invite people now, or later from the Staff page. Each person gets an email to choose a password.') }}</p><a class="btn btn-plain mb-4" href="{{ route('tenant.staff.create') }}"><i class="bi bi-person-plus" aria-hidden="true"></i>{{ __('Invite staff') }}</a>
        @else @include('tenant.settings._'.$step) @endif
        <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit">{{ $step === 'team' ? __('Finish setup') : __('Save and continue') }}</button>
            @if ($steps[$step]['optional'] && $step !== 'team')<button class="btn btn-plain" type="submit" name="skip" value="1">{{ __('Skip this step') }}</button>@endif</div>
    </x-form>
    <form class="mt-3" method="post" action="{{ route('tenant.setup.later') }}">@csrf<button class="btn btn-link p-0">{{ __('Finish later') }}</button></form>
</x-layouts.auth>
