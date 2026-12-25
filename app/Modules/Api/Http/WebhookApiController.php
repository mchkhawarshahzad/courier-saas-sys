<?php

namespace App\Modules\Api\Http;

use App\Modules\Api\Models\WebhookEndpoint;
use App\Modules\Api\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Webhooks, managed by the program itself. */
class WebhookApiController
{
    public function __construct(private readonly Webhooks $webhooks) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => WebhookEndpoint::query()->where('merchant_id', $request->user()->merchant_id)->orderBy('id')->get()->map($this->shape(...))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:500'], 'events' => ['required', 'array', 'list'], 'events.*' => ['string']]);
        $endpoint = $this->webhooks->subscribe($request->user(), $request->user()->merchant, $data['url'], $data['events']);

        // Shown this once, to check signatures with.
        return response()->json(['data' => [...$this->shape($endpoint), 'secret' => $endpoint->secret]], 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $endpoint = WebhookEndpoint::query()->where('merchant_id', $request->user()->merchant_id)->where('ulid', $id)->first() ?? abort(404);
        $this->webhooks->remove($endpoint);

        return response()->json(['data' => $this->shape($endpoint)]);
    }

    /** @return array<string, mixed> */
    private function shape(WebhookEndpoint $e): array
    {
        return ['id' => $e->ulid, 'url' => $e->url, 'events' => $e->events, 'is_active' => $e->is_active, 'failing_since' => Shape::time($e->failing_since)];
    }
}
