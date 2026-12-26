@php $cities = $site->cities(); $map = \App\Modules\Website\NetworkMap::draw($lists->branches()); $names = \App\Core\Support\Regions::countries(); $many = $cities->pluck('country')->unique()->count() > 1; @endphp
@if ($cities->isNotEmpty())<section class="w-band"><div class="wrap">@include('site.sections._lead')<div @class(['w-coverage', 'mapped' => $map])>
    <div><ul class="cities">@foreach ($cities->take(60) as $city)<li>{{ $city->city }}@if ($many) <span class="soft">{{ $names[$city->country] ?? $city->country }}</span>@endif</li>@endforeach</ul>@if ($cities->count() > 60)<p class="soft mt-2">{{ __('and :count more', ['count' => $cities->count() - 60]) }}</p>@endif
        <p class="mt-3 mb-0"><a href="{{ $site->to('branches') }}">{{ __('Find a branch') }}</a></p></div>
    @if ($map)<x-network-map :map="$map" names />@endif
</div></div></section>@endif
