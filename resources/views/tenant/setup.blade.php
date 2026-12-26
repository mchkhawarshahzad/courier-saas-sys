<x-layouts.auth :title="__('Set up your company')" broad>
    <h1>{{ __('Set up :name', ['name' => $tenant->name]) }}</h1>
    <ol class="steps mb-4">@foreach ($steps as $key => $s)@php $done = \App\Modules\Company\SetupProgress::isDone($tenant, $key); @endphp
        <li @class(['done' => $done && $key !== $step, 'now' => $key === $step]) @if ($key === $step) aria-current="step" @endif><span class="mark">@if ($done && $key !== $step)<i class="bi bi-check" aria-hidden="true"></i>@else{{ $loop->iteration }}@endif</span><div>@if ($key === $step)<strong>{{ $s['title'] }}</strong>@else<a href="{{ route('tenant.setup', $key) }}">{{ $s['title'] }}</a>@endif<div class="soft small">{{ $s['text'] }}</div></div></li>@endforeach</ol>
    @if ($step === 'data')<div class="mb-4">@include('tenant.merchants._import')</div>@endif
    <x-form :action="route('tenant.setup.store', $step)" :files="$step === 'branding'">
        @if ($step === 'team')
            <p>{{ __('Invite people now, or later from the Staff page. Each person gets an email to choose a password.') }}</p><a class="btn btn-plain mb-4" href="{{ route('tenant.staff.create') }}"><i class="bi bi-person-plus" aria-hidden="true"></i>{{ __('Invite staff') }}</a>
        @elseif ($step === 'data')
            <p>{{ __('You can do this later too, from the Merchants page. Shipments are imported from the Shipments page.') }}</p>
        @elseif ($step === 'sample')
            <p>{{ __('We book one shipment from your company to your company, without a price. Nobody else gets a message about it. You can print its label, scan it and follow it on your website.') }}</p>
            <p>{{ __('If you have no branch yet, one is made at the address of your company. Change it whenever you like.') }}</p>
        @else @include('tenant.settings._'.$step) @endif
        <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit">{{ match ($step) { 'team', 'data' => __('Continue'), 'sample' => __('Book the sample'), default => __('Save and continue') } }}</button>
            @if ($steps[$step]['optional'] && ! in_array($step, ['team', 'data'], true))<button class="btn btn-plain" type="submit" name="skip" value="1">{{ __('Skip this step') }}</button>@endif</div>
    </x-form>
    <form class="mt-3" method="post" action="{{ route('tenant.setup.later') }}">@csrf<button class="btn btn-link p-0">{{ __('Finish later') }}</button></form>
</x-layouts.auth>
