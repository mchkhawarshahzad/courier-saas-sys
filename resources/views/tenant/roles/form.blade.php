@php $title = $role->exists ? $role->name : ($role->audience === 'merchant' ? __('New portal role') : __('New role')); $on = old('_token') ? old('permissions', []) : $granted; @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.roles.index')" :back-label="__('Roles')">
        @if ($role->exists && $role->audience !== 'rider')@can('roles.manage')<a class="btn btn-plain" href="{{ route('tenant.roles.create', ['copy' => $role->ulid]) }}">{{ __('Copy to new role') }}</a>@endcan @endif
        @if ($role->exists && $editable && ! $role->is_system)<form method="post" action="{{ route('tenant.roles.destroy', $role) }}" data-confirm="{{ __('Delete :name?', ['name' => $role->name]) }}" data-confirm-text="{{ __('Roles that people still have cannot be deleted.') }}" data-confirm-button="{{ __('Delete') }}">@csrf @method('delete')<button class="btn btn-bad">{{ __('Delete') }}</button></form>@endif
    </x-page-head>
    @unless ($editable)<div class="notice mb-3"><i class="bi bi-lock" aria-hidden="true"></i><p>{{ $role->audience === 'rider' ? __('Riders get this role from the work you choose for them.') : ($role->isFixed() ? __('This role always has every permission, including ones added later.') : __('You can view this role but not change it.')) }}</p></div>@endunless
    <x-form :action="$role->exists ? route('tenant.roles.update', $role) : route('tenant.roles.store')" :method="$role->exists ? 'put' : 'post'"><fieldset @disabled(! $editable)><div class="stack" style="max-width:860px">
        @unless ($role->exists)<input type="hidden" name="audience" value="{{ $role->audience }}">@endunless<section class="panel"><div class="panel-body"><x-field name="name" label="Name" :value="$role->name" /><x-field name="description" label="Description" :value="$role->description" optional /></div></section>
        @foreach ($modules as $module => $permissions)@php $slug = Str::slug($module); @endphp
            <section class="panel"><div class="panel-head"><h2>{{ __($module) }}</h2>@if ($editable)<div class="form-check m-0"><input class="form-check-input" type="checkbox" id="all-{{ $slug }}" data-check-all="{{ $slug }}"><label class="form-check-label" for="all-{{ $slug }}">{{ __('All') }}</label></div>@endif</div><div class="panel-body">
                @foreach ($permissions as $key => $p)@php $may = in_array($key, $grantable, true); @endphp
                    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $key }}" id="perm-{{ Str::slug($key) }}" data-group="{{ $slug }}" @checked(in_array($key, $on, true)) @disabled(! $may)><label class="form-check-label" for="perm-{{ Str::slug($key) }}">{{ __($p['label']) }}<span class="d-block soft small">{{ __($p['description']) }}@if ($editable && ! $may) · {{ __('You do not have this permission yourself') }}@endif</span></label></div>@endforeach</div></section>
        @endforeach
        @if ($editable)<div class="d-flex gap-2"><button class="btn btn-primary" type="submit">{{ __('Save role') }}</button><a class="btn" href="{{ route('tenant.roles.index') }}">{{ __('Cancel') }}</a></div>@endif
    </div></fieldset></x-form>
</x-layouts.panel>
