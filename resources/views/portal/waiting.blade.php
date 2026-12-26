@php use App\Modules\Merchants\Enums\MerchantStatus as S; use App\Modules\Merchants\Models\MerchantDocument as D; @endphp
<x-layouts.panel :title="__('Overview')">
    <x-page-head :title="$merchant->business_name"><x-slot:meta><p><x-tag :tone="$merchant->status->tone()">{{ __($merchant->status->label()) }}</x-tag></p></x-slot:meta></x-page-head>
    <section class="panel" style="max-width:760px"><div class="panel-body">
        @if ($merchant->status === S::Pending)
            <h2>{{ __('We are checking your application') }}</h2><p>{{ __('We tell you by email as soon as your account is open. Until then you cannot book.') }}</p>
            @if ($missing = \App\Modules\Merchants\Http\Portal\PortalController::missing($merchant))<p>{{ __('It goes faster when we have these documents:') }}</p><ul>@foreach ($missing as $name)<li>{{ $name }}</li>@endforeach</ul>@if ($mayUpload)<a class="btn btn-primary" href="{{ route('tenant.portal.business') }}">{{ __('Send documents') }}</a>@endif
            @elseif ($documents->contains('status', 'waiting'))<p class="m-0">{{ __('We have your documents and are reading them.') }}</p>@endif
        @else<h2>{{ $merchant->status === S::Rejected ? __('Your application was not accepted') : __('Your account is on hold') }}</h2>
            @if ($merchant->status_reason)<p>{{ $merchant->status_reason }}</p>@endif<p class="m-0">{{ __('Contact us if you have questions. You can still see your shipments.') }}</p>@endif
    </div></section>
</x-layouts.panel>
