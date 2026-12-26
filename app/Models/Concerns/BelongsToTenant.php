<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Tenancy\CrossTenantAccess;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model) {
            $model->tenant_id ??= app(TenantContext::class)->tenantId();
        });

        static::saving(function (Model $model) {
            $current = app(TenantContext::class)->tenantId();
            $owner = $model->tenant_id ?? $current;

            if ($current !== null && (int) $owner !== $current) {
                throw new CrossTenantAccess('Cannot save a record that belongs to another tenant.');
            }

            if ($model->exists && $model->isDirty('tenant_id')) {
                throw new CrossTenantAccess('A record cannot be moved to another tenant.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
