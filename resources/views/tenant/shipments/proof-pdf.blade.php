@php $zone = $company->timezone; @endphp
<!doctype html><html><head><meta charset="utf-8"><style>
@page { margin: 16mm; } body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #14222a; } h1 { font-size: 16pt; margin: 0; } h2 { font-size: 10pt; margin: 0 0 2mm; color: #52636d; } .head { border-bottom: 1.5pt solid #14222a; padding-bottom: 4mm; margin-bottom: 6mm; } .mono { font-family: "DejaVu Sans Mono", monospace; }
table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 1.4mm 0; } td.l { width: 45mm; color: #52636d; } .two td { width: 50%; padding-right: 6mm; } .box { border: .75pt solid #7d8d97; padding: 3mm; margin-top: 6mm; } img { max-width: 100%; }
</style></head><body>
<div class="head"><h1>{{ $company->name }}</h1><div>{{ __('Proof of delivery') }} <b class="mono">{{ $s->tracking_no }}</b></div></div>
<table class="two"><tr>@foreach (['sender' => 'Sender', 'receiver' => 'Receiver'] as $p => $l)<td><h2>{{ __($l) }}</h2><b>{{ $s->{$p.'_name'} }}</b><br>@foreach ($s->addressLines($p) as $line){{ $line }}<br>@endforeach</td>@endforeach</tr></table>
<div class="box"><table>
<tr><td class="l">{{ __('Handed to') }}</td><td><b>{{ $proof->recipient }}</b>@if ($proof->relation && $proof->relation !== 'self') ({{ __(\App\Modules\Dispatch\Models\ProofOfDelivery::RELATIONS[$proof->relation]) }})@endif</td></tr>
<tr><td class="l">{{ __('When') }}</td><td>{{ $proof->delivered_at->setTimezone($zone)->format('d M Y, H:i T') }}</td></tr><tr><td class="l">{{ __('Handed over by') }}</td><td>{{ $proof->delivered_by }}</td></tr>
<tr><td class="l">{{ __('Pieces') }}</td><td>{{ __(':n of :total', ['n' => $proof->pieces, 'total' => $proof->pieces_total]) }}</td></tr>
@if ($s->order_ref)<tr><td class="l">{{ __('Order reference') }}</td><td>{{ $s->order_ref }}</td></tr>@endif
@unless ($proof->money('amount_due')->isZero())<tr><td class="l">{{ __('Amount collected') }}</td><td>{{ $proof->money('amount_collected')->format() }}</td></tr>@endunless
@if ($proof->code_verified_at)<tr><td class="l">{{ __('Delivery code') }}</td><td>{{ __('Checked') }}</td></tr>@endif
@if ($proof->latitude !== null)<tr><td class="l">{{ __('Position') }}</td><td>{{ round((float) $proof->latitude, 5) }}, {{ round((float) $proof->longitude, 5) }}</td></tr>@endif
@if ($proof->note)<tr><td class="l">{{ __('Note') }}</td><td>{{ $proof->note }}</td></tr>@endif
</table></div>
@if ($signature)<div class="box"><h2>{{ __('Signature') }}</h2><img src="{{ $signature }}" style="height: 34mm" alt=""></div>@endif
@if ($photo)<div class="box"><h2>{{ __('Photo') }}</h2><img src="{{ $photo }}" style="max-height: 95mm" alt=""></div>@endif
</body></html>
