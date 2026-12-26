@php
    $title = $branch->exists ? __('Edit :name', ['name' => $branch->name]) : __('Add a branch');
    $coverage = old('coverage', $branch->exists ? $branch->coverage->map->only(['country', 'city', 'postal_prefix', 'pickup', 'delivery'])->all() : []);
@endphp
<x-layouts.panel :title="$title">
    <x-page-head :title="$title" :back="$branch->exists ? route('tenant.branches.show', $branch) : route('tenant.branches.index')" :back-label="$branch->exists ? $branch->name : __('Branches')" />
    <x-form :action="$branch->exists ? route('tenant.branches.update', $branch) : route('tenant.branches.store')" :method="$branch->exists ? 'put' : 'post'"><div class="stack">
        <div class="split even">
            <section class="panel"><div class="panel-head"><h2>{{ __('Branch') }}</h2></div><div class="panel-body">
                <div class="row g-3"><div class="col-sm-4"><x-field name="code" label="Code" :value="$branch->code" hint="Short, such as KHI." maxlength="12" /></div><div class="col-sm-8"><x-field name="name" label="Name" :value="$branch->name" /></div></div>
                <x-field name="type" label="Type" :options="$types" :value="$branch->type->value" />
                <x-field name="parent" label="Reports to" :options="$parents" :value="$branch->parent?->ulid" placeholder-option="No other branch" hint="Someone assigned to a region also sees the branches below it." optional />
                <x-field name="manager" label="Manager" :options="$managers" :value="$branch->manager?->ulid" placeholder-option="Nobody yet" optional />
                <div class="row g-3"><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" :value="$branch->phone" optional /></div><div class="col-sm-6"><x-field name="email" type="email" label="Email" :value="$branch->email" optional /></div></div>
            </div></section>
            <section class="panel"><div class="panel-head"><h2>{{ __('Address') }}</h2></div><div class="panel-body">
                <x-address :model="$branch" :countries="$countries" />
                <div class="row g-3"><div class="col-sm-6"><x-field name="latitude" label="Latitude" :value="$branch->latitude" inputmode="decimal" optional /></div><div class="col-sm-6"><x-field name="longitude" label="Longitude" :value="$branch->longitude" inputmode="decimal" optional /></div></div>
            </div></section>
        </div>
        <section class="panel"><div class="panel-head"><h2>{{ __('Areas covered') }}</h2><button type="button" class="btn btn-sm btn-plain" data-row-add="coverage"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Add an area') }}</button></div><div class="panel-body">
            <p class="soft measure">{{ __('When a shipment is booked to one of these places, this branch is suggested as its destination. A postcode start is more exact than the whole city and wins.') }}</p>
            <div data-rows="coverage">@foreach ($coverage as $i => $row)@include('tenant.branches._coverage-row')@endforeach</div>
            <template id="coverage-row">@include('tenant.branches._coverage-row', ['i' => '__i__', 'row' => []])</template>
        </div></section>
        <section class="panel"><div class="panel-head"><h2>{{ __('Opening hours') }}</h2></div><div class="panel-body">
            <p class="soft">{{ __('Leave a day empty when the branch is closed.') }}</p>
            <div class="hours">@foreach (\App\Modules\Branches\Models\Branch::WEEKDAYS as $day => $name)@php $e = $errors->first("hours.$day.close") ?: $errors->first("hours.$day.open"); @endphp
                <fieldset><legend>{{ __($name) }}</legend><div class="d-flex gap-2 align-items-center">
                    <input class="form-control @if ($e) is-invalid @endif" type="time" name="hours[{{ $day }}][open]" value="{{ old("hours.$day.open", $branch->opening_hours[$day][0] ?? '') }}" aria-label="{{ __(':day, opens', ['day' => __($name)]) }}"><span class="soft">{{ __('to') }}</span>
                    <input class="form-control @if ($e) is-invalid @endif" type="time" name="hours[{{ $day }}][close]" value="{{ old("hours.$day.close", $branch->opening_hours[$day][1] ?? '') }}" aria-label="{{ __(':day, closes', ['day' => __($name)]) }}"></div>@if ($e)<div class="invalid-feedback">{{ $e }}</div>@endif</fieldset>@endforeach</div>
        </div><div class="panel-foot"><button class="btn btn-primary" type="submit">{{ $branch->exists ? __('Save branch') : __('Add branch') }}</button><a class="btn" href="{{ $branch->exists ? route('tenant.branches.show', $branch) : route('tenant.branches.index') }}">{{ __('Cancel') }}</a></div></section>
    </div></x-form>
</x-layouts.panel>
