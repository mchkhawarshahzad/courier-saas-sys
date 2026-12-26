{{-- An A4 paper of the company, for Dompdf. --}}
@props(['number', 'company', 'settings', 'title', 'merchant'])
@php $lines = fn (array $parts) => array_filter($parts, filled(...)); @endphp
<!doctype html><html><head><meta charset="utf-8"><title>{{ $number }}</title><style>
@page { margin: 16mm 16mm 20mm; } body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; line-height: 1.4; color: #14222a; } h1 { font-size: 18pt; margin: 0 0 1mm; } h2 { font-size: 9pt; margin: 0 0 1mm; color: #52636d; font-weight: normal; } .soft { color: #52636d; } .mono { font-family: "DejaVu Sans Mono", monospace; }
table { width: 100%; border-collapse: collapse; } td, th { vertical-align: top; text-align: left; } .end { text-align: right; } .head { margin-bottom: 10mm; } .head td { width: 50%; } .items th { font-weight: normal; color: #52636d; border-bottom: 1pt solid #14222a; padding: 1.5mm 0; } .items td { border-bottom: .5pt solid #c9d2d7; padding: 1.5mm 0; } .items .end { width: 27mm; } .sum { width: 80mm; margin: 5mm 0 8mm auto; } .sum td { padding: 1mm 0; } .sum .total td { border-top: 1pt solid #14222a; font-weight: bold; font-size: 11pt; padding-top: 2mm; }
</style></head><body>
<table class="head"><tr><td><b style="font-size: 12pt">{{ $company->name }}</b><br>@foreach ($lines([$company->address, $company->city, $company->phone, $company->email, $settings->tax_number ? __('Tax number :n', ['n' => $settings->tax_number]) : null]) as $l){{ $l }}<br>@endforeach</td>
<td class="end"><h1>{{ $title }}</h1><span class="mono">{{ $number }}</span>{{ $facts }}</td></tr></table>
<h2>{{ __('For') }}</h2><p style="margin: 0 0 8mm"><b>{{ $merchant->business_name }}</b><br>@foreach ($lines([$merchant->line1, $merchant->line2, trim($merchant->postal_code.' '.$merchant->city), $merchant->country, $merchant->tax_number ? __('Tax number :n', ['n' => $merchant->tax_number]) : null]) as $l){{ $l }}<br>@endforeach</p>
{{ $slot }}
</body></html>
