<?php

namespace App\Modules\Api\Http;

use App\Modules\Api\Models\ApiKey;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * A write that is sent twice runs once. The first request leaves a row under a unique key before it
 * works; whoever comes second waits for its answer and gets the same one.
 */
class Idempotent
{
    /** A request that has not finished by now has died with its process, and its work was rolled back. */
    private const DEAD_AFTER = 90;

    private const WAIT = 15;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');
        $given = (string) $request->header('Idempotency-Key');

        if (! preg_match('/^[\x21-\x7E]{1,100}\z/', $given)) {
            return ApiError::response(400, 'idempotency_key_missing', 'Send an "Idempotency-Key" header of 1 to 100 characters, such as a UUID, and the same one when you repeat this request.');
        }

        $where = ['tenant_id' => $key->tenant_id, 'api_key_id' => $key->id, 'key' => $given];
        $hash = hash('sha256', $request->method().' '.$request->path()."\n".$request->getContent());
        DB::table('idempotency_keys')->where($where)->where('expires_at', '<=', now())->delete();

        for ($until = microtime(true) + self::WAIT; ;) {
            if (DB::table('idempotency_keys')->insertOrIgnore([...$where, 'request_hash' => $hash, 'started_at' => now(), 'expires_at' => now()->addDay()]) === 1) {
                break;
            }

            $row = DB::table('idempotency_keys')->where($where)->first();

            if ($row === null) {
                continue;
            }

            if (! hash_equals($row->request_hash, $hash)) {
                return ApiError::response(422, 'idempotency_key_reused', 'This Idempotency-Key was used for a different request. Take a new one.');
            }

            if ($row->status !== null) {
                return JsonResponse::fromJsonString($row->response, $row->status, ['Idempotent-Replayed' => 'true']);
            }

            // Only one of those waiting takes over: the start is part of the condition.
            if (Carbon::parse($row->started_at)->lt(now()->subSeconds(self::DEAD_AFTER)) && DB::table('idempotency_keys')->where('id', $row->id)->where('started_at', $row->started_at)->whereNull('status')->update(['started_at' => now()]) === 1) {
                break;
            }

            if (microtime(true) > $until) {
                return tap(ApiError::response(409, 'still_running', 'The first request with this Idempotency-Key is still running. Try again shortly.'), fn ($r) => $r->headers->set('Retry-After', '5'));
            }

            usleep(150_000);
        }

        // Also the key under which the work itself is recorded, so even a takeover books nothing twice.
        $request->attributes->set('operation_id', Uuid::uuid5(Uuid::NAMESPACE_URL, "api:{$key->ulid}:{$given}")->toString());
        $response = $next($request);

        // Nothing was decided: the same key may be tried again.
        in_array($response->getStatusCode(), [401, 409, 429], true) || $response->getStatusCode() >= 500
            ? DB::table('idempotency_keys')->where($where)->delete()
            : DB::table('idempotency_keys')->where($where)->update(['status' => $response->getStatusCode(), 'response' => $response->getContent()]);

        return $response;
    }
}
