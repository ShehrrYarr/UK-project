<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if ($context->tenantId() !== null) {
            $builder->where($model->qualifyColumn('tenant_id'), $context->tenantId());

            return;
        }

        if (! $context->isBypassed()) {
            throw MissingTenantContext::for($model::class);
        }
    }
}
