@php use App\Tenancy\Enums\TenantStatus; $support = app(\App\Core\Settings\PlatformSettings::class)->get('support_email'); @endphp
<x-layouts.auth :title="__('Not available')">
    @if ($status === TenantStatus::Pending)<h1>{{ __('Waiting for approval') }}</h1><p>{{ __('We are reviewing this company. The owner gets an email when the account opens.') }}</p>
    @elseif ($status === TenantStatus::Suspended)<h1>{{ __('Account suspended') }}</h1><p>{{ __('This company\'s account is suspended. Its data is kept.') }}</p>
    @else<h1>{{ __('Account closed') }}</h1><p>{{ __('This company\'s account is closed.') }}</p>@endif
    <p class="m-0">{{ __('Questions?') }} <a href="mailto:{{ $support }}">{{ $support }}</a></p>
</x-layouts.auth>
