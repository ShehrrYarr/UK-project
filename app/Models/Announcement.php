<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPerson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** News for one branch, or for all when it has no shop. "user" is who wrote it. */
class Announcement extends TenantModel
{
    use BelongsToPerson;

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }

    /** @param  list<int>  $shopIds */
    public function scopeForShops(Builder $query, array $shopIds): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('shop_id')->orWhereIn('shop_id', $shopIds));
    }
}
