<div class="w-form"><div><h2>{{ __('Write to us') }}</h2><x-form :action="$site->to('contact')">
    @include('site.tools._trap')
    <div class="row g-3"><div class="col-sm-6"><x-field name="name" label="Name" autocomplete="name" /></div><div class="col-sm-6"><x-field name="email" type="email" label="Email" autocomplete="email" /></div></div>
    <div class="row g-3"><div class="col-sm-6"><x-field name="phone" type="tel" label="Phone" autocomplete="tel" optional /></div><div class="col-sm-6"><x-field name="topic" label="What is it about?" :options="array_map(__(...), \App\Modules\Website\Models\ContactMessage::TOPICS)" /></div></div>
    <x-field name="tracking_no" label="Tracking number" optional /><x-field name="message" type="textarea" label="Message" rows="6" maxlength="4000" />
    <button class="btn btn-primary">{{ __('Send message') }}</button></x-form></div>
    <div><h2>{{ __('Reach us directly') }}</h2>@include('site.tools._contact')@if ($branches->isNotEmpty())<p class="mt-4"><a href="{{ $site->to('branches') }}">{{ trans_choice('{1} See our branch|[2,*] See all :count branches', $branches->count()) }}</a></p>@endif</div></div>
