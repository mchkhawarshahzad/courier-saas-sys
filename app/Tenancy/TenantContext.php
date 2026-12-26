<?php

namespace App\Tenancy;

use App\Tenancy\Exceptions\MissingTenantContext;
use App\Tenancy\Models\Tenant;
use Closure;

/**
 * Whose data the current request, job or command may touch.
 *
 * Three modes: a tenant is set; platform mode (super admin and system code that
 * may read across tenants); or none, in which tenant models refuse to query.
 */
class TenantContext
{
    private ?Tenant $tenant = null;

    private bool $platform = false;

    public function enter(Tenant $tenant): void
    {
        $this->tenant = $tenant;
        $this->platform = false;
    }

    public function enterPlatform(): void
    {
        $this->tenant = null;
        $this->platform = true;
    }

    public function forget(): void
    {
        $this->tenant = null;
        $this->platform = false;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function tenantOrFail(): Tenant
    {
        return $this->tenant ?? throw new MissingTenantContext;
    }

    public function id(): ?int
    {
        return $this->tenant?->id;
    }

    public function idOrFail(): int
    {
        return $this->tenantOrFail()->id;
    }

    public function isPlatform(): bool
    {
        return $this->platform;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Tenant $tenant, Closure $callback): mixed
    {
        return $this->restoring(function () use ($tenant, $callback) {
            $this->enter($tenant);

            return $callback();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsPlatform(Closure $callback): mixed
    {
        return $this->restoring(function () use ($callback) {
            $this->enterPlatform();

            return $callback();
        });
    }

    private function restoring(Closure $callback): mixed
    {
        [$tenant, $platform] = [$this->tenant, $this->platform];

        try {
            return $callback();
        } finally {
            [$this->tenant, $this->platform] = [$tenant, $platform];
        }
    }
}
