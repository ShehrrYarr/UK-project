<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class LoyaltyEntry extends TenantModel
{
    protected function casts(): array
    {
        return ['points' => 'integer', 'remaining' => 'integer', 'expires_at' => 'datetime'];
    }

    /** Lots with points that can still be spent. */
    public function scopeUsable(Builder $query): void
    {
        $query->where('remaining', '>', 0)->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
