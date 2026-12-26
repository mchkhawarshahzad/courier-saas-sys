<x-layouts.panel :title="__('Request of a person')">
    <x-page-head :title="__('Security and privacy')" />
    @include('tenant.privacy._tabs')
    <div class="stack" style="max-width: 760px">
        <section class="panel"><div class="panel-head"><h2>{{ __('Who is asking?') }}</h2></div><div class="panel-body">
            <p>{{ __('Find what the company knows about somebody who sends or receives parcels. Enter the number, the email address or both.') }}</p>
            <form method="get" action="{{ route('tenant.privacy.person') }}">
                <x-field name="phone" type="tel" label="Telephone number" :value="$asked['phone'] ?? null" optional />
                <x-field name="email" type="email" label="Email" :value="$asked['email'] ?? null" optional />
                <button class="btn btn-primary" type="submit">{{ __('Find') }}</button></form></div></section>
        @if ($person)
            @php $nothing = array_sum($counts) === 0 && $person->accounts === []; @endphp
            <section class="panel"><div class="panel-head"><h2>{{ __('Found') }}</h2></div>
                @if ($nothing)<x-empty icon="person-x" :title="__('Nothing is known about this person')" />
                @else
                    <div class="panel-body"><dl class="facts">
                        @foreach ($person->accounts as $a)<dt>{{ $a->type->value === 'merchant' ? __('Account at a merchant') : __('Customer account') }}</dt><dd>{{ $a->name }}<div class="soft small">{{ $a->email }}</div></dd>@endforeach
                        @foreach (['sent' => __('Parcels sent'), 'received' => __('Parcels received'), 'addresses' => __('Saved addresses'), 'messages' => __('Messages'), 'tickets' => __('Tickets')] as $key => $label)<dt>{{ $label }}</dt><dd class="num">{{ number_format($counts[$key]) }}</dd>@endforeach
                    </dl></div>
                    <div class="panel-foot"><form method="post" action="{{ route('tenant.privacy.export') }}">@csrf<input type="hidden" name="phone" value="{{ $asked['phone'] ?? '' }}"><input type="hidden" name="email" value="{{ $asked['email'] ?? '' }}"><button class="btn btn-plain"><i class="bi bi-download" aria-hidden="true"></i> {{ __('Download as a file') }}</button></form></div>
                @endif
            </section>
            @unless ($nothing)
                <section class="panel"><div class="panel-head"><h2>{{ __('Erase') }}</h2></div><div class="panel-body">
                    @if ($blockers)
                        <p>{{ __('This is not possible yet:') }}</p><ul class="mb-0">@foreach ($blockers as $b)<li>{{ $b }}</li>@endforeach</ul>
                    @else
                        <p>{{ __('Name, number, email and address are replaced on every parcel, signatures and photos are deleted, and accounts are closed. Amounts, dates and cities stay, so the accounts still add up. It cannot be undone.') }}</p>
                        <x-form :action="route('tenant.privacy.erase')" scope="erase"><input type="hidden" name="phone" value="{{ $asked['phone'] ?? '' }}"><input type="hidden" name="email" value="{{ $asked['email'] ?? '' }}">
                            <div class="form-check mb-3"><input class="form-check-input @error('checked') is-invalid @enderror" type="checkbox" name="checked" value="1" id="checked"><label class="form-check-label" for="checked">{{ __('I checked that this person is who they say they are') }}</label>@error('checked')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                            <button class="btn btn-bad" type="submit">{{ __('Erase this person') }}</button></x-form>
                    @endif</div></section>
            @endunless
        @endif
    </div>
</x-layouts.panel>
