<?php

namespace App\Models\Concerns;

use App\Models\Shop;
use App\Tenancy\CrossTenantAccess;
use App\Tenancy\ShopScope;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** For records that always belong to exactly one shop. */
trait BelongsToShop
{
    public static function bootBelongsToShop(): void
    {
        static::addGlobalScope(new ShopScope);

        static::creating(function (Model $model) {
            $model->shop_id ??= app(TenantContext::class)->shopId();
        });

        static::saving(function (Model $model) {
            $current = app(TenantContext::class)->shopId();

            if ($current !== null && $model->shop_id !== null && (int) $model->shop_id !== $current) {
                throw new CrossTenantAccess('Cannot save a record that belongs to another shop.');
            }
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
