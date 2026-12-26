<?php

namespace App\Modules\Api\Http;

use App\Modules\Api\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');

        return in_array($scope, $key->scopes, true) ? $next($request) : ApiError::response(403, 'missing_scope', "This key does not have the scope \"{$scope}\".");
    }
}
