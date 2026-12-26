<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Till extends ShopModel
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }
}
