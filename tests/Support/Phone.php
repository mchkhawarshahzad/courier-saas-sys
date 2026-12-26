<?php

namespace Tests\Support;

use App\Modules\Riders\Models\Rider;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** What the rider app sends, through the real API. */
trait Phone
{
    use Finance;

    private ?string $token = null;

    protected function api(Tenant $tenant, string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        $response = $this->withHeaders(['Accept' => 'application/json', 'X-App-Version' => '1.0.0', 'X-Locale' => 'en', 'Authorization' => 'Bearer '.$this->token, ...$headers])->{$method}($this->url($tenant, "/api/rider/v1{$path}"), $data);
        $this->flushHeaders();

        return $response;
    }

    protected function phoneOf(Tenant $tenant, Rider $rider, ?string $installation = null): string
    {
        $email = $this->in($tenant, fn () => $rider->user->email);

        return $this->token = $this->api($tenant, 'post', '/session', ['email' => $email, 'password' => self::PASSWORD, 'installation' => $installation ?? (string) Str::uuid(), 'name' => 'Pixel 8', 'platform' => 'android', 'version' => '1.0.0'])->assertCreated()->json('token');
    }

    protected function act(string $kind, array $data = [], ?Carbon $at = null): array
    {
        return ['uuid' => (string) Str::uuid(), 'kind' => $kind, 'at' => ($at ?? now())->toIso8601String(), 'data' => $data];
    }

    protected function send(Tenant $tenant, array $actions, bool $attended = false, ?Carbon $clock = null): TestResponse
    {
        return $this->api($tenant, 'post', '/actions', ['clock' => ($clock ?? now())->toIso8601String(), 'attended' => $attended, 'actions' => $actions])->assertOk();
    }

    protected function assertAll(string $status, TestResponse $response): void
    {
        foreach ($response->json('results') as $i => $result) {
            $this->assertSame($status, $result['status'], "Action {$i}: ".$result['message']);
        }
    }

    protected function upload(Tenant $tenant, string $kind): string
    {
        $uuid = (string) Str::uuid();
        $this->api($tenant, 'post', '/uploads', ['uuid' => $uuid, 'kind' => $kind, 'file' => $kind === 'photo' ? UploadedFile::fake()->image('p.jpg', 60, 60) : UploadedFile::fake()->image('s.png', 60, 30)])->assertNoContent();

        return $uuid;
    }
}
