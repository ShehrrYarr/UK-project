<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopStock extends ShopModel
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'low_stock_threshold' => 'decimal:4',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function isLow(): bool
    {
        return bccomp($this->quantity, $this->low_stock_threshold ?? $this->ingredient->low_stock_threshold, 4) <= 0;
    }
}
