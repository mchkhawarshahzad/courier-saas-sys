@php $title = $user->exists ? $user->name : __('Invite staff'); $chosen = old('roles', $user->exists ? $user->roles->pluck('ulid')->all() : []); $locked = ! $mayManage; @endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :text="$user->exists ? $user->email : __('They get an email with a link to choose a password.')" :back="route('tenant.staff.index')" :back-label="__('Staff')">
        @if ($user->exists && $mayManage)
            @if ($user->is_active && ! $user->hasPassword())@can('users.create')<form method="post" action="{{ route('tenant.staff.invite', $user) }}">@csrf<button class="btn btn-plain">{{ __('Send invitation again') }}</button></form>@endcan @endif
            @can('users.deactivate')@unless ($user->is(auth()->user()))
                @if ($user->is_active)<form method="post" action="{{ route('tenant.staff.active', $user) }}" data-confirm="{{ __('Deactivate :name?', ['name' => $user->name]) }}" data-confirm-text="{{ __('They are signed out and cannot sign in. Their records stay.') }}" data-confirm-button="{{ __('Deactivate') }}">@csrf @method('put')<input type="hidden" name="active" value="0"><button class="btn btn-bad">{{ __('Deactivate') }}</button></form>
                @else<form method="post" action="{{ route('tenant.staff.active', $user) }}">@csrf @method('put')<input type="hidden" name="active" value="1"><button class="btn btn-primary">{{ __('Reactivate') }}</button></form>@endif
            @endunless @endcan
        @endif
    </x-page-head>
    @if ($locked)<div class="notice mb-3"><i class="bi bi-lock" aria-hidden="true"></i><p>{{ __('You can view this account but not change it.') }}</p></div>@endif
    <x-form :action="$user->exists ? route('tenant.staff.update', $user) : route('tenant.staff.store')" :method="$user->exists ? 'put' : 'post'"><fieldset @disabled($locked)><div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Details') }}</h2></div><div class="panel-body"><x-field name="name" label="Full name" :value="$user->name" /><x-field name="email" type="email" label="Email" :value="$user->email" hint="Used to sign in." /><x-field name="phone" type="tel" label="Phone" :value="$user->phone" optional /><x-field name="job_title" label="Job title" :value="$user->job_title" optional /></div>
            @if ($branches->isNotEmpty())<div class="panel-head border-top"><h2>{{ __('Branches') }}</h2></div><div class="panel-body"><p class="soft">{{ __('Decides whose shipments they see. Roles with “See every branch” see all of them anyway.') }}</p>
                <div class="d-grid gap-2">@foreach ($branches as $b)@php $v = old("branches.{$b->ulid}", $assigned[$b->ulid] ?? ''); @endphp<div class="d-flex justify-content-between align-items-center gap-3"><label for="b-{{ $b->ulid }}">{{ $b->title() }}</label><select class="form-select form-select-sm w-auto" id="b-{{ $b->ulid }}" name="branches[{{ $b->ulid }}]"><option value="">{{ __('No') }}</option><option value="branch" @selected($v === 'branch')>{{ __('This branch') }}</option><option value="region" @selected($v === 'region')>{{ __('With all below it') }}</option></select></div>@endforeach</div></div>@endif</section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Roles') }}</h2></div><div class="panel-body">
            @if ($locked)<p class="m-0">{{ $user->roles->pluck('name')->join(', ') }}</p>
            @else<p class="soft">{{ __('Several roles add up. Roles with more rights than yours are not listed.') }}</p>@error('roles')<div class="invalid-feedback mb-2">{{ __('Choose at least one role.') }}</div>@enderror
                <div class="d-grid gap-2">@foreach ($roles as $role)<label class="choice py-2"><span class="d-flex gap-2"><input class="form-check-input" type="checkbox" name="roles[]" value="{{ $role->ulid }}" @checked(in_array($role->ulid, $chosen, true))><span><span class="fw-medium">{{ $role->name }}</span><span class="d-block soft small">{{ $role->description }}</span></span></span></label>@endforeach</div>@endif
        </div>@unless ($locked)<div class="panel-foot"><button class="btn btn-primary" type="submit">{{ $user->exists ? __('Save changes') : __('Send invitation') }}</button><a class="btn" href="{{ route('tenant.staff.index') }}">{{ __('Cancel') }}</a></div>@endunless</section>
    </div></fieldset></x-form>
</x-layouts.panel>
