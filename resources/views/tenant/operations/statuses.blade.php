<x-layouts.panel :title="__('Statuses')">
    <x-page-head :title="__('Services and rates')">@can('operations.manage')<a class="btn btn-primary" href="{{ route('tenant.operations.status.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Add a status') }}</a>@endcan</x-page-head>
    @include('tenant.operations._tabs', ['tab' => 'statuses'])
    <section class="panel"><table class="table table-hover table-stack"><thead><tr><th scope="col">{{ __('Status') }}</th><th scope="col">{{ __('Customers read') }}</th><th scope="col">{{ __('Next steps') }}</th></tr></thead><tbody>
        @foreach ($statuses as $s)<tr><td><a class="main" href="{{ route('tenant.operations.status', $s) }}">{{ $s->label }}</a><div class="mt-1"><x-tag :tone="$s->category->tone()">{{ __($s->category->label()) }}</x-tag></div></td><td data-label="{{ __('Customers read') }}">{{ $s->is_public ? $s->public_label : __('Hidden') }}</td><td data-label="{{ __('Next steps') }}">@if ($s->category->isClosed())<span class="soft">{{ __('Final') }}</span>@else{{ collect($steps->get($s->code, []))->map(fn ($r) => $statuses[$r->to_status]->label.($r->same_branch_only ? ' ('.__('same branch').')' : ''))->when($s->category->value === 'held', fn ($c) => $c->prepend(__('Back to the status before')))->join(', ') ?: '–' }}@endif</td></tr>@endforeach
    </tbody></table></section>
</x-layouts.panel>
