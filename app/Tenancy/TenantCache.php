<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Support\Facades\Cache;

/** Cache whose keys carry the tenant id, so equal keys never collide across companies. */
class TenantCache
{
    public function __construct(private readonly TenantContext $context) {}

    public function get(string $key): mixed
    {
        return Cache::get($this->key($key));
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        Cache::put($this->key($key), $value, $seconds);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, int $seconds, Closure $callback): mixed
    {
        return Cache::remember($this->key($key), $seconds, $callback);
    }

    public function forget(string $key): void
    {
        Cache::forget($this->key($key));
    }

    private function key(string $key): string
    {
        return "tenant:{$this->context->idOrFail()}:{$key}";
    }
}
