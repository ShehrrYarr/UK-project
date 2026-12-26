<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Modifier extends ShopModel
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'ingredient_qty' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
