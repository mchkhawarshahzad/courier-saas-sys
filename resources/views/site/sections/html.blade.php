@if (! empty($c['body']))<section class="w-band"><div class="wrap w-prose" style="max-width:none">{!! $site->fill(\App\Modules\Website\SafeHtml::custom($c['body']), true) !!}</div></section>@endif
