<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierGroup extends ShopModel
{
    protected function casts(): array
    {
        return [
            'min_select' => 'integer',
            'max_select' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(Modifier::class);
    }
}
