<?php

namespace App\Models\Concerns;

use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** shop_id null = shared by the whole brand; set = private to that shop. */
trait OptionallyBelongsToShop
{
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function scopeAvailableTo(Builder $query, Shop $shop): void
    {
        $query->where($this->qualifyColumn('is_active'), true)
            ->where(fn (Builder $q) => $q
                ->whereNull($this->qualifyColumn('shop_id'))
                ->orWhere($this->qualifyColumn('shop_id'), $shop->id));
    }
}
