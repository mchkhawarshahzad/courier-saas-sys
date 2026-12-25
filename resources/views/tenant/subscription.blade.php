@php $support = app(\App\Core\Settings\PlatformSettings::class)->get('support_email'); $may = auth()->user()->hasPermission('subscription.view'); @endphp
<x-layouts.panel :title="__('Subscription')">
    <x-page-head :title="__('Subscription')" />
    @unless ($subscription?->status->givesAccess())<div class="notice bad mb-3"><i class="bi bi-lock" aria-hidden="true"></i><p><strong>{{ __('Your subscription has ended.') }}</strong> {{ __('Your data is kept. To continue, contact') }} <a href="mailto:{{ $support }}">{{ $support }}</a>.</p></div>@endunless
    @if (! $may)<p>{{ __('Ask a company owner about the subscription.') }}</p>
    @elseif ($subscription)
    <div class="split">
        <div class="stack">
            <section class="panel"><div class="panel-head"><h2>{{ __('What is included') }}</h2></div><table class="table table-stack fit"><thead><tr><th scope="col">{{ __('Feature') }}</th><th scope="col" class="end">{{ __('Included') }}</th><th scope="col" class="end">{{ __('In use') }}</th></tr></thead><tbody>
                @foreach ($features as $f)<tr><td>{{ __($f['label']) }}@if ($f['phase'])<span class="soft small d-block">{{ __('Available in a later release') }}</span>@endif</td><td data-label="{{ __('Included') }}" class="end num">{{ \App\Modules\Billing\FeatureCatalogue::describe($f['key'], $f['value']) }}</td><td data-label="{{ __('In use') }}" class="end num">{{ $f['used'] === null ? '–' : number_format($f['used']) }}</td></tr>@endforeach</tbody></table></section>
            <section class="panel"><div class="panel-head"><h2>{{ __('History') }}</h2></div><table class="table table-stack fit"><thead><tr><th scope="col">{{ __('Event') }}</th><th scope="col">{{ __('Plan') }}</th><th scope="col">{{ __('Until') }}</th><th scope="col">{{ __('Reference') }}</th><th scope="col">{{ __('Date') }}</th></tr></thead><tbody>
                @foreach ($events as $e)<tr><td class="wide">{{ __(ucfirst(str_replace('_', ' ', $e->event))) }}@if ($e->note)<div class="soft small">{{ $e->note }}</div>@endif</td><td data-label="{{ __('Plan') }}"><span>{{ $e->plan->name }}<span class="soft small d-block num">{{ $e->price() }}</span></span></td><td data-label="{{ __('Until') }}" class="num">@time($e->period_end, 'j M Y')</td><td data-label="{{ __('Reference') }}" class="mono">{{ $e->reference ?? '–' }}</td><td data-label="{{ __('Date') }}" class="num">@time($e->created_at, 'j M Y')</td></tr>@endforeach</tbody></table>@if ($events->hasPages())<div class="panel-foot">{{ $events->links() }}</div>@endif</section>
        </div>
        <section class="panel"><div class="panel-head"><h2>{{ $subscription->plan->name }}</h2><x-tag :tone="$subscription->status->tone()">{{ __($subscription->status->label()) }}</x-tag></div><div class="panel-body"><dl class="facts">
            <dt>{{ __('Price') }}</dt><dd class="num">{{ $subscription->price() }} / {{ __($subscription->billing_interval->per()) }}</dd><dt>{{ __('Period') }}</dt><dd class="num">@time($subscription->current_period_start, 'j M Y') – @time($subscription->current_period_end, 'j M Y')</dd>
            @if ($subscription->deadline())<dt>{{ $subscription->cancel_at_period_end ? __('Ends') : __('Renew by') }}</dt><dd class="num">@time($subscription->deadline(), 'j F Y')</dd>@endif</dl>
            <p class="soft mt-3 mb-0">{{ __('To renew or change your plan, write to') }} <a href="mailto:{{ $support }}">{{ $support }}</a>.</p></div></section>
    </div>
    @endif
</x-layouts.panel>
