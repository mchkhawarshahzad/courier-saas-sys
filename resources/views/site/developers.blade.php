@php
    use Illuminate\Support\Str; $base = $api['servers'][0]['url']; $schemas = $api['components']['schemas']; $scheme = fn (array $s) => isset($s['$ref']) ? Str::afterLast($s['$ref'], '/') : null;
    // The type of a field in words, with a link when it has its own list of fields.
    $kind = function (array $s) use (&$kind, $scheme) { if ($n = $scheme($s)) { return '<a href="#'.e($n).'">'.e($n).'</a>'; } if (isset($s['anyOf'])) { return implode(' or ', array_map($kind, $s['anyOf'])); } $t = (array) ($s['type'] ?? 'any'); return in_array('array', $t, true) ? 'list of '.$kind($s['items']) : e(implode(' or ', $t)).(isset($s['enum']) ? ': '.implode(', ', array_map(fn ($v) => '<code>'.e((string) $v).'</code>', array_filter($s['enum'], is_scalar(...)))) : ''); };
@endphp
<x-layouts.website :title="__('For developers')" :description="'API of '.$api['info']['title']"><div dir="ltr" lang="en"><div class="w-title"><div class="wrap"><h1>API for your own programs</h1><p>Book, track, print labels and read your statements from your shop or your own system.</p></div></div>
<div class="w-tool"><div class="wrap w-docs">
    <nav aria-label="On this page"><ul><li><a href="#start">Start</a></li><li><a href="#rules">Rules</a></li><li><a href="#webhooks">Webhooks</a></li><li><a href="#requests">Requests</a></li><li><a href="#fields">Fields</a></li></ul></nav>
    <div class="w-prose">
        <h2 id="start">Start</h2><ol><li>Sign in to the <a href="/merchant/api">merchant portal</a>, open API and webhooks, and make a key.</li><li>Try it:<pre class="code" tabindex="0">curl {{ $base }}/me -H "Authorization: Bearer ck_YOUR_KEY"</pre></li><li>Take a client, or make your own from the <a href="/developers/openapi.json">OpenAPI file</a>. Each client is one file without packages; it repeats what failed for a moment and checks webhook signatures.</li></ol>
        <p>@foreach ($clients as $k => [$name])<a class="btn btn-plain me-2 mb-2" href="/developers/clients/{{ $k }}">{{ $name }}</a>@endforeach</p>
        @php $order = ['service' => $service, 'receiver' => ['name' => 'Sana Malik', 'phone' => '+92 300 1234567', 'line1' => '12 Mall Road', 'city' => 'Karachi'], 'pieces' => [['weight' => '1.2', 'contents' => 'Books']], 'cod_amount' => '3000', 'order_ref' => '1001'];
            $json = str_replace(['":', '","', '},"', '],"'], ['": ', '", "', '}, "', '], "'], json_encode($order)); $php = strtr($json, ['{' => '[', '}' => ']', '": ' => "' => ", '"' => "'"]); @endphp
        <details open><summary>PHP</summary><pre class="code" tabindex="0">require 'courier.php';
$courier = new Courier('{{ $base }}', getenv('COURIER_KEY'));

$shipment = $courier->post('/shipments', {{ $php }}, ['Idempotency-Key' => 'order-1001'])['data'];

echo $shipment['number'];
file_put_contents('label.pdf', $courier->get("/shipments/{$shipment['number']}/label", [], 'application/pdf'));</pre></details>
        <details><summary>JavaScript</summary><pre class="code" tabindex="0">import { writeFile } from 'node:fs/promises';
import { Courier } from './courier.mjs';
const courier = new Courier('{{ $base }}', process.env.COURIER_KEY);

const { data: shipment } = await courier.post('/shipments', {{ $json }}, { 'Idempotency-Key': 'order-1001' });

console.log(shipment.number);
await writeFile('label.pdf', await courier.get(`/shipments/${shipment.number}/label`, {}, 'application/pdf'));</pre></details>
        <details><summary>Python</summary><pre class="code" tabindex="0">import os
from courier import Courier
courier = Courier("{{ $base }}", os.environ["COURIER_KEY"])

shipment = courier.post("/shipments", {{ $json }}, {"Idempotency-Key": "order-1001"})["data"]

print(shipment["number"])
open("label.pdf", "wb").write(courier.get(f"/shipments/{shipment['number']}/label", accept="application/pdf"))</pre></details>
        <h2 id="rules">Rules</h2>
        <h3>Keys</h3><p>Send the key as <code>Authorization: Bearer ck_…</code>. It belongs to one merchant and can do only what you ticked. Keep it on your server: whoever has it can use it. Lost it? Revoke it and make a new one.</p>
        <h3>Nothing twice</h3><p>Requests that make something need the header <code>Idempotency-Key</code>, up to 100 characters. When an answer got lost, send the same request with the same key: you get the first answer again, for 24 hours. The same key with other content is refused.</p>
        <h3>Limits</h3><p>120 requests a minute for each key; <code>X-RateLimit-Remaining</code> says how many are left. The plan of {{ $api['info']['title'] }} can have a limit for each month. Above a limit you get 429 with <code>Retry-After</code> in seconds.</p>
        <h3>Errors</h3><p>Every error has the same shape. <code>code</code> is for programs, <code>message</code> for people, <code>errors</code> says what is wrong with which field. Tell us the <code>request_id</code> if you need help.</p>
        <table><thead><tr><th scope="col">Status</th><th scope="col">Meaning</th><th scope="col">What to do</th></tr></thead><tbody>@foreach ([['400, 404, 422', 'Something in the request', 'Change it. The same request fails again.'], ['401, 403', 'The key', 'See whether it still works and has the scope.'], ['409', 'The first request still runs', 'Wait for Retry-After and send it again.'], ['429', 'Too many', 'Wait for Retry-After.'], ['5xx, no answer', 'We or the network', 'Send it again with the same Idempotency-Key, with growing pauses.']] as $r)<tr>@foreach ($r as $c)<td>{{ $c }}</td>@endforeach</tr>@endforeach</tbody></table>
        <h3>Money, weight and time</h3><p>Amounts and weights are text with a point, such as <code>"1500.0000"</code>, next to a currency. Kilograms and centimetres. Moments are in UTC.</p>
        <h3>Versions</h3><p>This is version 1. We add fields and requests without a new version, so ignore what you do not know. What would break your program gets a new address, and version 1 stays for at least a year after that.</p>
        <h2 id="webhooks">Webhooks</h2><p>We call your address with <code>POST</code> when something happens. Answer with any 2xx within 10 seconds, and do slow work afterwards.</p>
        <table><thead><tr><th scope="col">Event</th><th scope="col">When</th></tr></thead><tbody>@foreach ($api['webhooks'] as $k => $w)<tr><td><code>{{ $k }}</code></td><td>{{ $w['post']['summary'] }}</td></tr>@endforeach</tbody></table>
        <pre class="code" tabindex="0">{"id": "01JX…", "type": "shipment.status_changed", "created_at": "2026-06-15T09:30:00Z",
 "data": {"number": "TRK2600001372", "order_ref": "1001", "status": "delivered", "status_group": "delivered", …}}</pre>
        <p><strong>Check the signature.</strong> <code>X-Courier-Signature: t=TIME,v1=HEX</code> is the HMAC-SHA256 of <code>TIME.BODY</code> with the secret of your webhook. The clients do it: <code>Courier::event($body, $header, $secret)</code>. Refuse events older than five minutes.</p>
        <p><strong>An event can arrive twice, or after a later one.</strong> Remember the <code>id</code> and ignore what you know. For the present state ask for the shipment.</p>
        <p>Without a 2xx we try again after 1, 5 and 30 minutes, 2, 6, 12 and 24 hours. After three days without any success the webhook is switched off and you get an email. You see every call in the portal and can send it again.</p>
        <h2 id="requests">Requests</h2><p>All start with <code>{{ $base }}</code>.</p>
        @foreach ($api['paths'] as $path => $methods)@foreach ($methods as $method => $o)@php $schema = $o['requestBody']['content']['application/json']['schema'] ?? null; $good = collect($o['responses'])->first(fn ($r, $s) => (int) $s < 300); $shape = $good['content']['application/json']['schema']['properties']['data'] ?? null; @endphp
            <details class="w-op"><summary><code><b>{{ strtoupper($method) }}</b> {{ $path }}</code> <span>{{ $o['summary'] }}</span></summary><div>{!! Str::markdown($o['description'] ?? '', ['html_input' => 'escape']) !!}
                @if ($o['parameters'] ?? [])<table><tbody>@foreach ($o['parameters'] as $p)<tr><td><code>{{ $p['name'] }}</code><br><small>{{ $p['in'] }}@if ($p['required'] ?? false), needed @endif</small></td><td>{!! $kind($p['schema']) !!}. {{ $p['description'] ?? '' }}</td></tr>@endforeach</tbody></table>@endif
                @if ($schema)<h4>Send</h4>@if ($scheme($schema)) <p>{!! $kind($schema) !!}</p>@else @include('site._fields', ['schema' => $schema])@endif @endif
                <h4>Answer</h4><p>@if ($shape)<code>data</code>: {!! $kind($shape) !!}@else{{ implode(' or ', array_keys($good['content'] ?? [])) }}@endif</p></div></details>@endforeach @endforeach
        <h2 id="fields">Fields</h2>@foreach ($schemas as $name => $s)<h3 id="{{ $name }}">{{ $name }}</h3>@include('site._fields', ['schema' => $s])@endforeach
    </div>
</div></div></div></x-layouts.website>
