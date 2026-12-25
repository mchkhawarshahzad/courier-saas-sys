<?php

namespace App\Modules\Api\Http;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Api\Models\WebhookDelivery;
use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Api\Webhooks;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Messaging\Models\Happening;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Keys, webhooks and the request log, for the merchant. Staff see the keys on the merchant's page and can revoke them. */
class PortalApiController
{
    public function __construct(private readonly ApiKeys $keys, private readonly Webhooks $webhooks, private readonly TenantContext $context) {}

    public function index(Request $request): View
    {
        $merchant = $request->user()->merchant_id;

        return view('portal.api', [
            'base' => $this->context->tenantOrFail()->url('/api/v1'), 'keys' => ApiKey::query()->where('merchant_id', $merchant)->orderByRaw('revoked_at is not null')->orderByDesc('id')->limit(50)->get(),
            'endpoints' => WebhookEndpoint::query()->where('merchant_id', $merchant)->orderBy('id')->get(), 'open' => $request->user()->merchant->status->value === 'active',
        ]);
    }

    public function log(Request $request): View
    {
        $f = $request->validate(['only' => ['nullable', Rule::in(['errors'])], 'id' => ['nullable', 'string', 'max:36']]);

        return view('portal.api-log', ['f' => $f, 'requests' => DB::table('api_request_logs as l')->join('api_keys as k', 'k.id', '=', 'l.api_key_id')->where('l.tenant_id', $this->context->idOrFail())->where('k.merchant_id', $request->user()->merchant_id)
            ->when($f['only'] ?? null, fn ($q) => $q->where('l.status', '>=', 400))->when($f['id'] ?? null, fn ($q, $v) => $q->where('l.request_id', $v))->orderByDesc('l.id')->select('l.*', 'k.name as key_name')->simplePaginate(50)->withQueryString()]);
    }

    public function storeKey(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:70'], 'scopes' => ['required', 'array'], 'scopes.*' => [Rule::in(array_keys(ApiKey::SCOPES))], 'expires' => ['nullable', 'date_format:Y-m-d', 'after:today']], ['scopes.required' => __('Choose at least one thing the key may do.')]);
        $until = isset($data['expires']) ? Carbon::parse($data['expires'], $this->context->tenantOrFail()->timezone)->endOfDay()->utc() : null;
        [, $token] = $this->keys->create($request->user(), $request->user()->merchant, $data['name'], array_values($data['scopes']), $until);

        return back()->with('secret', ['title' => __('Your new key'), 'value' => $token]);
    }

    public function revokeKey(Request $request, ApiKey $key): RedirectResponse
    {
        abort_unless($key->merchant_id === $request->user()->merchant_id, 404);
        $this->keys->revoke($key);

        return back()->with('status', __('The key no longer works.'));
    }

    /** Staff, for example when a merchant reports a key as stolen. */
    public function revokeFor(Request $request, Merchant $merchant, ApiKey $key): RedirectResponse
    {
        abort_unless($key->merchant_id === $merchant->id && Merchant::query()->visibleTo($request->user())->whereKey($merchant->id)->exists(), 404);
        $this->keys->revoke($key);

        return back()->with('status', __('The key no longer works.'));
    }

    public function storeWebhook(Request $request): RedirectResponse
    {
        $data = $this->webhook($request);
        $endpoint = $this->webhooks->subscribe($request->user(), $request->user()->merchant, $data['url'], $data['events']);

        return back()->with('secret', ['title' => __('Signing secret of the webhook'), 'value' => $endpoint->secret]);
    }

    public function updateWebhook(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->own($request, $webhook);
        $this->webhooks->change($webhook, [...$this->webhook($request), 'is_active' => $request->boolean('is_active')]);

        return back()->with('status', __('Saved.'));
    }

    public function newSecret(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->own($request, $webhook);

        return back()->with('secret', ['title' => __('Signing secret of the webhook'), 'value' => $this->webhooks->newSecret($webhook)]);
    }

    public function removeWebhook(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->own($request, $webhook);
        $this->webhooks->remove($webhook);

        return redirect()->route('tenant.portal.api.index')->with('status', __('The webhook is removed.'));
    }

    public function deliveries(Request $request, WebhookEndpoint $webhook): View
    {
        $this->own($request, $webhook);

        return view('portal.webhook', ['w' => $webhook, 'deliveries' => $webhook->deliveries()->orderByDesc('id')->simplePaginate(30)]);
    }

    public function ping(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->own($request, $webhook);
        $this->webhooks->ping($webhook);

        return redirect()->route('tenant.portal.api.webhooks.show', $webhook)->with('status', __('A test event is on its way.'));
    }

    public function again(Request $request, WebhookEndpoint $webhook, WebhookDelivery $delivery): RedirectResponse
    {
        $this->own($request, $webhook);
        abort_unless($delivery->endpoint_id === $webhook->id, 404);
        $this->webhooks->again($delivery);

        return back()->with('status', __('It is being sent again.'));
    }

    /** @return array{url: string, events: list<string>} */
    private function webhook(Request $request): array
    {
        $data = $request->validate(['url' => ['required', 'url:https'.(config('services.outbound.allow_private') ? ',http' : ''), 'max:500'], 'events' => ['required', 'array'], 'events.*' => [Rule::in(array_keys(Happening::KINDS))]], ['events.required' => __('Choose at least one event.')]);

        return ['url' => $data['url'], 'events' => array_values($data['events'])];
    }

    private function own(Request $request, WebhookEndpoint $webhook): void
    {
        abort_unless($webhook->merchant_id === $request->user()->merchant_id, 404);
    }
}
