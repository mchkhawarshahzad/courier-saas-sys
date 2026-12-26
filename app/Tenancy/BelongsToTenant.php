<?php

namespace App\Tenancy;

use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Exceptions\MissingTenantContext;
use App\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For every model whose table has a tenant_id. Reads are limited to the current
 * tenant and writes that would cross tenants throw.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $context = app(TenantContext::class);

            if (! $context->isPlatform()) {
                $query->where($query->getModel()->qualifyColumn('tenant_id'), $context->idOrFail());
            }
        });

        static::creating(function (self $model) {
            $context = app(TenantContext::class);

            if (! $context->isPlatform()) {
                $model->tenant_id ??= $context->idOrFail();
            }

            if ($model->tenant_id === null) {
                throw new MissingTenantContext;
            }
        });

        static::saving(fn (self $model) => self::guardTenantWrite($model));
        static::deleting(fn (self $model) => self::guardTenantWrite($model));
    }

    private static function guardTenantWrite(self $model): void
    {
        $context = app(TenantContext::class);

        if ($model->exists && $model->isDirty('tenant_id')) {
            throw CrossTenantAccess::writing(class_basename($model));
        }

        if ($context->isPlatform() || $model->tenant_id === null) {
            return;
        }

        if ((int) $model->tenant_id !== $context->idOrFail()) {
            throw CrossTenantAccess::writing(class_basename($model));
        }
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
