<?php

namespace App\Modules\Api\Http;

use Illuminate\Http\JsonResponse;

/** Errors of the API have one shape. "code" is for programs and never changes within a version. */
class ApiError
{
    /** @param  array<string, list<string>>  $errors */
    public static function response(int $status, string $code, string $message, array $errors = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'errors' => (object) $errors, 'request_id' => request()->attributes->get('request_id')], $status);
    }

    public static function code(int $status): string
    {
        return match ($status) {
            401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict', 413 => 'too_large', 422 => 'invalid', 429 => 'too_many_requests',
            default => $status >= 500 ? 'server_error' : 'bad_request',
        };
    }
}
