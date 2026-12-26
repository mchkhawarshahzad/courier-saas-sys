<x-layouts.panel :title="__('Roles')">
    <x-page-head :title="__('Roles')" :text="__('A role is a set of permissions. People can have more than one.')">@can('roles.manage')<a class="btn btn-primary" href="{{ route('tenant.roles.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('New role') }}</a>@endcan</x-page-head>
    <div class="stack">
        @foreach ([[__('Staff roles'), $staffRoles, null, \App\Modules\Identity\PermissionCatalogue::keys()], [__('Merchant portal roles'), $portalRoles, __('Merchants give these to their own colleagues.'), \App\Modules\Identity\PermissionCatalogue::portalKeys()], [__('Rider roles'), $riderRoles, __('Chosen by the kind of work on the page of a rider.'), \App\Modules\Identity\PermissionCatalogue::riderKeys()]] as [$heading, $list, $note, $keys])@php $total = count($keys); @endphp
        <section class="panel"><div class="panel-head"><h2>{{ $heading }}</h2>@if ($note)<span class="soft small">{{ $note }}</span>@if ($list === $portalRoles)@can('roles.manage')<a class="btn btn-sm btn-plain ms-auto" href="{{ route('tenant.roles.create', ['for' => 'merchant']) }}">{{ __('New portal role') }}</a>@endcan @endif @endif</div>
            <table class="table table-stack"><thead><tr><th scope="col">{{ __('Role') }}</th><th scope="col">{{ __('Type') }}</th><th scope="col" class="end">{{ __('Permissions') }}</th><th scope="col" class="end">{{ __('People') }}</th></tr></thead><tbody>
                @foreach ($list as $role)<tr><td class="wide"><a class="main" href="{{ route('tenant.roles.edit', $role) }}">{{ $role->name }}</a><div class="soft small">{{ $role->description }}</div></td><td data-label="{{ __('Type') }}">{{ $role->is_system ? __('Default') : __('Custom') }}</td><td data-label="{{ __('Permissions') }}" class="end num">{{ count($role->permissionKeys()) }} / {{ $total }}</td><td data-label="{{ __('People') }}" class="end num">{{ $role->users_count }}</td></tr>@endforeach
            </tbody></table></section>
        @endforeach
    </div>
</x-layouts.panel>
