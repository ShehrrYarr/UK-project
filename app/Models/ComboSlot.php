<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ComboSlot extends ShopModel
{
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function combo(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'menu_item_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(ComboSlotOption::class);
    }
}
