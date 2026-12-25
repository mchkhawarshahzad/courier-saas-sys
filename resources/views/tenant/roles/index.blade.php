<x-layouts.panel :title="__('Roles')">
    <x-page-head :title="__('Roles')" :text="__('A role is a set of permissions. People can have more than one.')">@can('roles.manage')<a class="btn btn-primary" href="{{ route('tenant.roles.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('New role') }}</a>@endcan</x-page-head>
    <div class="stack">
        @foreach ([[__('Staff roles'), $staffRoles, null], [__('Merchant portal roles'), $portalRoles, __('Used when the merchant portal opens in a later release. They cannot be given to staff.')]] as [$heading, $list, $note])
        <section class="panel"><div class="panel-head"><h2>{{ $heading }}</h2>@if ($note)<span class="soft small">{{ $note }}</span>@endif</div>
            <table class="table table-stack"><thead><tr><th scope="col">{{ __('Role') }}</th><th scope="col">{{ __('Type') }}</th><th scope="col" class="end">{{ __('Permissions') }}</th><th scope="col" class="end">{{ __('People') }}</th></tr></thead><tbody>
                @foreach ($list as $role)<tr><td class="wide">@if ($role->audience === 'staff')<a class="main" href="{{ route('tenant.roles.edit', $role) }}">{{ $role->name }}</a>@else<span class="fw-medium">{{ $role->name }}</span>@endif<div class="soft small">{{ $role->description }}</div></td><td data-label="{{ __('Type') }}">{{ $role->is_system ? __('Default') : __('Custom') }}</td><td data-label="{{ __('Permissions') }}" class="end num">{{ count($role->permissionKeys()) }} / {{ $total }}</td><td data-label="{{ __('People') }}" class="end num">{{ $role->users_count }}</td></tr>@endforeach
            </tbody></table></section>
        @endforeach
    </div>
</x-layouts.panel>
