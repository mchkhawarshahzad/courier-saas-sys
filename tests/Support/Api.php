<?php

namespace Tests\Support;

use App\Modules\Api\ApiKeys;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Merchants\Models\Merchant;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/** A merchant's program. Every answer is compared with the OpenAPI description. */
trait Api
{
    private ?string $token = null;

    protected function key(Tenant $tenant, Merchant $merchant, ?array $scopes = null, mixed $expires = null): ApiKey
    {
        return $this->in($tenant, function () use ($tenant, $merchant, $scopes, $expires) {
            [$key, $this->token] = app(ApiKeys::class)->create($this->owner($tenant), $merchant, 'Shop', $scopes ?? array_keys(ApiKey::SCOPES), $expires);

            return $key;
        });
    }

    protected function api(Tenant $tenant, string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => (string) Str::uuid(), ...$headers])->json($method, $this->url($tenant, "/api/v1{$path}"), $data);
        $this->flushHeaders();
        $this->assertDescribed($method, $response);

        return $response;
    }

    /** The answer has the status, the type and exactly the fields that the description promises. */
    private function assertDescribed(string $method, TestResponse $response): void
    {
        static $description = null;
        $description ??= json_decode(json_encode((require app_path('Modules/Api/openapi.php'))('http://alpha.courier.test', 'Alpha')));
        $path = '/'.ltrim(Str::after($this->app['router']->current()?->uri() ?? '', 'api/v1'), '/');
        $status = (string) $response->getStatusCode();

        if (! $response->baseResponse instanceof JsonResponse && ! str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            $types = array_keys((array) $description->paths->{$path}->{strtolower($method)}->responses->{$status}->content);
            $this->assertContains(Str::before((string) $response->headers->get('Content-Type'), ';'), $types);

            return;
        }

        $schema = $description->paths->{$path}->{strtolower($method)}->responses->{$status}->content->{'application/json'}->schema ?? null;

        if ($schema === null) {
            $this->assertContains($response->getStatusCode(), [404, 405], "{$method} {$path} answered {$status}, which is not described: ".$response->getContent());
            $schema = $description->components->schemas->Error;
        }

        $result = (new Validator)->validate(json_decode($response->getContent()), (object) ['allOf' => [$schema], 'components' => $description->components]);
        $this->assertTrue($result->isValid(), "{$method} {$path} differs from its description: ".json_encode($result->error() ? (new ErrorFormatter)->format($result->error()) : null).' '.Str::limit($response->getContent(), 600));
    }
}
