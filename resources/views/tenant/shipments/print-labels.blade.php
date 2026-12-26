@php
    use App\Modules\Shipments\Codes;
    $company = app(\App\Tenancy\TenantContext::class)->tenantOrFail(); $a4 = $paper === 'a4'; $pieces = $shipments->flatMap(fn ($s) => $s->pieces->map(fn ($p) => [$s, $p]));
    $kg = fn ($v) => rtrim(rtrim($v, '0'), '.').' kg'; $fixed ??= false; $area = app(\App\Modules\Identity\Http\AuthArea::class); $query = ['document' => 'labels', 's' => $shipments->pluck('ulid')->all()];
@endphp
<x-layouts.print :title="trans_choice('{1} 1 label|[2,*] :count labels', $pieces->count())">
<x-slot:tools><a href="{{ $fixed ? request()->fullUrlWithQuery(['paper' => $a4 ? 'label' : 'a4']) : $area->route('shipments.print', [...$query, 'paper' => $a4 ? 'label' : 'a4']) }}">{{ $a4 ? __('Use label printer, 100 × 150 mm') : __('Use A4, four per sheet') }}</a></x-slot:tools>
<x-slot:style>
@page { size: {{ $a4 ? 'A4' : '100mm 150mm' }}; margin: 0; }
main { {!! $a4 ? 'display: grid; grid-template-columns: 105mm 105mm; width: 210mm; margin: 0 auto; background: #fff;' : 'display: grid; justify-content: center; gap: 8mm; padding: 8mm;' !!} }
.label { width: {{ $a4 ? '105mm' : '100mm' }}; height: {{ $a4 ? '148.5mm' : '150mm' }}; background: #fff; padding: {{ $a4 ? '5mm 6mm' : '4mm' }}; display: flex; flex-direction: column; overflow: hidden; break-inside: avoid; {!! $a4 ? 'outline: 1px dashed #999;' : 'break-after: page;' !!} }
@media print { main { padding: 0; gap: 0; } }
.top { display: flex; justify-content: space-between; align-items: baseline; border-bottom: 1.5pt solid #000; padding-bottom: 1.5mm; } .top b { font-size: 11pt; } .service { font-weight: bold; font-size: 11pt; border: 1.5pt solid #000; padding: .3mm 2mm; }
.route { display: flex; justify-content: space-between; align-items: center; font-weight: bold; font-size: 24pt; line-height: 1.1; padding: 1.5mm 0; border-bottom: .75pt solid #000; } .route small { font-size: 8pt; font-weight: normal; display: block; text-align: end; }
.to { padding: 2mm 0; border-bottom: .75pt solid #000; flex: 1; min-height: 0; overflow: hidden; } .to .who { font-size: 13pt; font-weight: bold; overflow-wrap: anywhere; } .to .line { font-size: 11pt; } .cap { font-size: 7.5pt; }
.from { font-size: 8pt; padding: 1.5mm 0; border-bottom: .75pt solid #000; max-height: 12mm; overflow: hidden; } .money { display: flex; border-bottom: .75pt solid #000; } .money > div { flex: 1; padding: 1.5mm 0; } .money > div + div { border-inline-start: .75pt solid #000; padding-inline-start: 2mm; } .money b { font-size: 13pt; display: block; }
.codes { display: grid; grid-template-columns: 1fr 24mm; gap: 3mm; padding-top: 2.5mm; align-items: center; } .codes .barcode { height: 17mm; padding: 0 4mm; } .codes .n { text-align: center; font-size: 11pt; font-weight: bold; margin-top: 1mm; } .qr { width: 24mm; height: 24mm; }
</x-slot:style>
@foreach ($pieces as [$s, $p])<article class="label">
    <div class="top"><b>{{ Str::limit($company->name, 32) }}</b><span class="service">{{ $s->service->code }}</span></div>
    <div class="route"><span>{{ $s->origin->code }} → {{ $s->destination->code ?? $s->receiver_country }}</span><small>{{ __('Piece :n of :all', ['n' => $p->piece_no, 'all' => $s->piece_count]) }}<br><bdi>{{ $kg($p->weight) }}</bdi><br>{{ $s->created_at->setTimezone($company->timezone)->format('d M Y') }}</small></div>
    <div class="to"><div class="cap">{{ __('To') }}</div><div class="who">{{ $s->receiver_name }}</div>@if ($s->receiver_company)<div class="line">{{ $s->receiver_company }}</div>@endif @foreach ($s->addressLines('receiver') as $line)<div class="line"><bdi>{{ $line }}</bdi></div>@endforeach<div class="line"><b><bdi dir="ltr">{{ $s->receiver_phone }}</bdi></b></div>@if ($s->instructions)<div class="cap">{{ Str::limit($s->instructions, 140) }}</div>@endif</div>
    <div class="from">{{ __('From') }}: {{ $s->sender_company ?? $s->sender_name }}, {{ $s->sender_line1 }}, {{ $s->sender_city }}. {{ $s->sender_phone }}</div>
    <div class="money"><div><span class="cap">{{ __('Collect at delivery') }}</span><b>{{ $s->dueOnDelivery()->isZero() ? __('Nothing') : $s->dueOnDelivery() }}</b></div><div><span class="cap">{{ __('Order reference') }}</span><b>{{ Str::limit($s->order_ref ?? '–', 16) }}</b></div></div>
    <div class="codes"><div>{!! Codes::barcode($p->barcode) !!}<div class="n mono">{{ $p->barcode }}</div></div>{!! Codes::qr($company->url('/track?n='.$s->tracking_no)) !!}</div>
</article>@endforeach
</x-layouts.print>
