@if (session('sent'))@include('site.tools._sent', ['more' => __('After you have chosen a password you can send your documents. We check them and open the account.')])
@else<div class="w-form"><x-form :action="$site->to('merchants')">
    @include('site.tools._trap')
    <h2>{{ __('Your business') }}</h2>
    <x-field name="business_name" label="Business name" autocomplete="organization" />
    <div class="row g-3"><div class="col-sm-6"><x-field name="tax_number" label="Tax or registration number" optional /></div><div class="col-sm-6"><x-field name="monthly_volume" label="Parcels a month" :options="array_map(__(...), \App\Modules\Merchants\Models\Merchant::VOLUMES)" /></div></div>
    <x-field name="shop" label="Website" type="url" placeholder="https://" optional />
    <x-address :model="new \App\Modules\Merchants\Models\Address(['line1' => null, 'line2' => null, 'city' => null, 'state' => null, 'postal_code' => null, 'country' => $country])" :countries="$countries" />
    <h2 class="mt-3">{{ __('Contact person') }}</h2>
    <x-field name="contact_name" label="Name" autocomplete="name" />
    <div class="row g-3"><div class="col-sm-6"><x-field name="email" type="email" label="Email" autocomplete="email" hint="You sign in with this address." /></div><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" autocomplete="tel" /></div></div>
    <div class="form-check mb-3"><input class="form-check-input @error('terms') is-invalid @enderror" type="checkbox" name="terms" value="1" id="terms" @checked(old('terms')) required @error('terms') aria-invalid="true" aria-describedby="terms-error" @enderror><label class="form-check-label" for="terms">{{ __('I accept the') }} @if ($terms = $site->link('page:terms'))<a href="{{ $terms }}" target="_blank">{{ __('terms and conditions') }}</a>@else{{ __('terms and conditions') }}@endif</label>@error('terms')<div class="invalid-feedback" id="terms-error">{{ $message }}</div>@enderror</div>
    <button class="btn btn-primary">{{ __('Send application') }}</button></x-form>
    <div><h2>{{ __('What happens next') }}</h2><ol class="ps-3"><li class="mb-2">{{ __('You get an email and choose a password.') }}</li><li class="mb-2">{{ __('You send your registration documents in the portal.') }}</li><li class="mb-2">{{ __('We check them and tell you by email. Then you can book.') }}</li></ol><p>{{ __('Already applied?') }} <a href="{{ $site->to('merchant-login') }}">{{ __('Sign in') }}</a></p></div></div>@endif
