<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IngredientPack extends TenantModel
{
    protected function casts(): array
    {
        return [
            'units_per_pack' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
