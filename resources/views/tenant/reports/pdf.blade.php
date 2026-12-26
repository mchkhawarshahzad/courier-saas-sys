@php $show = fn ($v) => match (true) { $v === null || $v === '' => '–', $v instanceof \App\Core\Money\Money => $v->isZero() ? '–' : $v->format(), $v instanceof \Carbon\CarbonInterface => $v->copy()->setTimezone($company->timezone)->format('Y-m-d H:i'), default => $v }; @endphp
<!doctype html><html><head><meta charset="utf-8"><title>{{ __($report->title()) }}</title><style>
@page { margin: 34px 34px 40px } body { font-family: "DejaVu Sans", sans-serif; font-size: 7.5px; color: #14222a } h1 { font-size: 16px; margin: 0 0 2px } p { margin: 0 0 8px; color: #52636d; font-size: 8.5px }
table { width: 100%; border-collapse: collapse } th { text-align: left; border-bottom: 1px solid #14222a; padding: 3px 4px } td { border-bottom: 1px solid #d5dde1; padding: 3px 4px; vertical-align: top } .end { text-align: right } .sum td { border: 0; padding: 0 16px 10px 0; font-size: 8.5px } .sum b { display: block; font-size: 11px }
</style></head><body>
<h1>{{ $company->name }} – {{ __($report->title()) }}</h1>
<p>{{ $report->usesPeriod() ? $filters->period->from->format('j M Y').' – '.$filters->period->to->format('j M Y') : now($company->timezone)->format('j M Y, H:i') }} · {{ __($report->text()) }}</p>
<table class="sum"><tr>@foreach ($summary as $label => $value)<td>{{ __($label) }}<b>{{ is_int($value) ? number_format($value) : $value }}</b></td>@if ($loop->iteration % 6 === 0 && ! $loop->last)</tr><tr>@endif @endforeach</tr></table>
<table><thead><tr>@foreach ($report->columns() as $c)<th @if (in_array($c[1] ?? '', ['number', 'money'], true)) class="end" @endif>{{ __($c[0]) }}</th>@endforeach</tr></thead><tbody>
@foreach ($rows as $row)<tr>@foreach ($report->columns() as $k => $c)<td @if (in_array($c[1] ?? '', ['number', 'money'], true)) class="end" @endif>{{ $show($row[$k]) }}</td>@endforeach</tr>@endforeach
</tbody></table></body></html>
