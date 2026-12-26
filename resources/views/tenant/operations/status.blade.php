@php
    use App\Modules\Shipments\Enums\StatusCategory;
    $title = $status->exists ? $status->label : __('Add a status'); $may = auth()->user()->hasPermission('operations.manage'); $closed = $status->exists && $status->category->isClosed();
    $permissions = collect(\App\Modules\Identity\PermissionCatalogue::modules()['Shipments'])->only(\App\Modules\Shipments\Models\ShipmentStatus::PERMISSIONS)->map(fn ($p) => __($p['label']))->all();
@endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="route('tenant.operations.statuses')" :back-label="__('Statuses')">
        @if ($may && $status->exists && ! $status->is_system)<form method="post" action="{{ route('tenant.operations.status.destroy', $status) }}" data-confirm="{{ __('Delete :name?', ['name' => $status->label]) }}" data-confirm-text="{{ __('Only possible while no shipment has used it.') }}" data-confirm-button="{{ __('Delete status') }}">@csrf @method('delete')<button class="btn btn-bad">{{ __('Delete status') }}</button></form>@endif
    </x-page-head>
    <x-form :action="$status->exists ? route('tenant.operations.status.update', $status) : route('tenant.operations.status.store')" :method="$status->exists ? 'put' : 'post'"><fieldset @disabled(! $may)><div class="split even">
        <section class="panel"><div class="panel-head"><h2>{{ __('Status') }}</h2></div><div class="panel-body">
            <x-field name="label" label="Name for staff" :value="$status->label" /><x-field name="public_label" label="What customers read" :value="$status->public_label" />
            @if ($status->exists)<p><span class="soft">{{ __('Meaning') }}:</span> {{ __($status->category->label()) }}</p>
            @else<x-field name="category" label="Meaning" :options="collect(StatusCategory::options())->except('booked')->all()" :value="$status->category->value" hint="Decides how it counts on the dashboard and in reports. It cannot be changed later." />@endif
            <x-field name="permission" label="Who may set it" :options="$permissions" :value="$status->permission" hint="People whose role includes this permission." />
            <x-switch name="is_public" label="Show to customers" :checked="$status->is_public" /><x-switch name="needs_remarks" label="Require a remark" :checked="(bool) $status->needs_remarks" />
        </div>@if ($may)<div class="panel-foot"><button class="btn btn-primary">{{ $status->exists ? __('Save status') : __('Add status') }}</button></div>@endif</section>
        <div class="stack">
            <section class="panel"><div class="panel-head"><h2>{{ __('What can follow') }}</h2></div><div class="panel-body">
                @if ($closed)<p class="m-0">{{ __('This status is final. Someone with the permission “Correct a final status” can reopen a shipment, with a reason.') }}</p>
                @else @if ($status->category->value === 'held')<p>{{ __('A shipment on hold can always go back to the status it had before.') }}</p>@endif
                    <div class="d-grid gap-2">@foreach ($statuses as $s)@continue($s->code === $status->code || $s->category === StatusCategory::Booked)@php $v = old("next.{$s->code}", array_key_exists($s->code, $steps) ? ($steps[$s->code] ? 'same' : 'yes') : ''); @endphp
                        <div class="d-flex justify-content-between align-items-center gap-3"><label for="next-{{ $s->code }}">{{ $s->label }}</label><select class="form-select form-select-sm w-auto" id="next-{{ $s->code }}" name="next[{{ $s->code }}]"><option value="">{{ __('No') }}</option><option value="yes" @selected($v === 'yes')>{{ __('Yes') }}</option><option value="same" @selected($v === 'same')>{{ __('Only within one branch') }}</option></select></div>@endforeach</div>@endif
            </div></section>
            @unless ($status->exists)<section class="panel"><div class="panel-head"><h2>{{ __('What can lead to it') }}</h2></div><div class="panel-body"><div class="d-grid gap-1">@foreach ($statuses as $s)@continue($s->category->isClosed())<div class="form-check"><input class="form-check-input" type="checkbox" name="before[]" value="{{ $s->code }}" id="before-{{ $s->code }}" @checked(in_array($s->code, old('before', []), true))><label class="form-check-label" for="before-{{ $s->code }}">{{ $s->label }}</label></div>@endforeach</div></div></section>@endunless
        </div>
    </div></fieldset></x-form>
</x-layouts.panel>
