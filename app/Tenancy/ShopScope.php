<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Narrows to the current shop. With no shop set, the tenant scope still applies. */
class ShopScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if ($shopId = app(TenantContext::class)->shopId()) {
            $builder->where($model->qualifyColumn('shop_id'), $shopId);
        }
    }
}
