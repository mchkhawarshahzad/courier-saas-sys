<x-layouts.panel :title="__('Security and privacy')">
    <x-page-head :title="__('Security and privacy')" />
    @include('tenant.privacy._tabs')
    <div class="stack" style="max-width: 760px">
        <section class="panel"><div class="panel-head"><h2>{{ __('Sign-in of staff') }}</h2></div><div class="panel-body">
            <x-form :action="route('tenant.privacy.security')" method="put" scope="security">
                <x-switch name="require_two_factor" label="Everybody needs two-factor sign-in" :checked="$tenant->require_two_factor" hint="Whoever has not set it up is asked to do so at the next page they open." />
                <p class="soft">{{ __(':done of :all staff accounts use it now.', ['done' => $protected, 'all' => $staff]) }}</p>
                <button class="btn btn-primary" type="submit">{{ __('Save') }}</button></x-form></div></section>
        <section class="panel"><x-form :action="route('tenant.privacy.retention')" method="put" scope="retention"><div class="panel-head"><h2>{{ __('How long records are kept') }}</h2></div>
            <div class="panel-body"><p>{{ __('What is older is removed every night and cannot be brought back. Invoices, payments and accounts are always kept.') }}</p>
                @foreach ($subjects as $key => $s)
                    <x-field :name="'days['.$key.']'" type="number" :label="$s['label']" :value="$days[$key]" append="{{ __('days') }}" :min="$s['min']" :max="$s['max']" inputmode="numeric" :hint="$s['text'].' '.__('From :min to :max days.', ['min' => number_format($s['min']), 'max' => number_format($s['max'])])" style="max-width: 9rem" />
                @endforeach
            </div><div class="panel-foot"><button class="btn btn-primary" type="submit">{{ __('Save times') }}</button></div></x-form></section>
    </div>
</x-layouts.panel>
