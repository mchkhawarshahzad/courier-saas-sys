@php
    use App\Modules\Shipments\Codes;
    $svg = fn (string $code) => 'data:image/svg+xml;base64,'.base64_encode($code);
    $kg = fn ($v) => rtrim(rtrim($v, '0'), '.').' kg';
@endphp
<!doctype html><html><head><meta charset="utf-8"><title>{{ $s->tracking_no }}</title><style>
@page { size: 100mm 150mm; margin: 4mm; } body { font-family: 'DejaVu Sans', sans-serif; margin: 0; font-size: 9pt; color: #000; } table { width: 100%; border-collapse: collapse; } td { padding: 0; vertical-align: middle; } .line { border-bottom: .75pt solid #000; } .end { text-align: right; } .cap { font-size: 6.5pt; }
.to { height: 56mm; vertical-align: top; padding-top: 2mm; overflow: hidden; } .to b { font-size: 12pt; }
</style></head><body>
@foreach ($s->pieces as $p)<div @if (! $loop->last) style="page-break-after: always" @endif>
<table><tr><td class="line" style="padding-bottom: 1.5mm"><b>{{ Str::limit($company->name, 28) }}</b></td><td class="line end" style="padding-bottom: 1.5mm"><b style="border: 1.5pt solid #000; padding: 0 2mm">{{ $s->service->code }}</b></td></tr>
<tr><td class="line" style="font-size: 20pt; font-weight: bold">{{ $s->origin->code }} → {{ $s->destination->code ?? $s->receiver_country }}</td><td class="line end cap">{{ __('Piece :n of :all', ['n' => $p->piece_no, 'all' => $s->piece_count]) }}<br>{{ $kg($p->weight) }}<br>{{ $s->created_at->setTimezone($company->timezone)->format('d M Y') }}</td></tr>
<tr><td class="line to" colspan="2"><div class="cap">{{ __('To') }}</div><b>{{ Str::limit($s->receiver_name, 60) }}</b><br>@if ($s->receiver_company){{ Str::limit($s->receiver_company, 60) }}<br>@endif @foreach ($s->addressLines('receiver') as $line){{ Str::limit($line, 90) }}<br>@endforeach<b style="font-size: 10pt">{{ $s->receiver_phone }}</b>@if ($s->instructions)<div class="cap">{{ Str::limit($s->instructions, 140) }}</div>@endif</td></tr>
<tr><td class="line cap" colspan="2" style="padding: 1.5mm 0">{{ __('From') }}: {{ Str::limit(($s->sender_company ?? $s->sender_name).', '.$s->sender_line1.', '.$s->sender_city.'. '.$s->sender_phone, 130) }}</td></tr>
<tr><td class="line" style="padding: 1mm 0"><div class="cap">{{ __('Collect at delivery') }}</div><b style="font-size: 11pt">{{ $s->dueOnDelivery()->isZero() ? __('Nothing') : $s->dueOnDelivery() }}</b></td><td class="line" style="padding: 1mm 0"><div class="cap">{{ __('Order reference') }}</div><b>{{ Str::limit($s->order_ref ?? '–', 14) }}</b></td></tr>
</table>
<table style="margin-top: 3mm"><tr><td style="width: 64mm; text-align: center"><img src="{{ $svg(Codes::barcode($p->barcode)) }}" style="width: 58mm; height: 16mm"><div style="font-weight: bold; margin-top: 1mm">{{ $p->barcode }}</div></td><td class="end"><img src="{{ $svg(Codes::qr($company->url('/track?n='.$s->tracking_no))) }}" style="width: 24mm; height: 24mm"></td></tr></table>
</div>@endforeach
</body></html>
