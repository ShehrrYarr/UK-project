<?php

namespace App\Models;

use App\Enums\AmountType;

class Discount extends ShopModel
{
    protected function casts(): array
    {
        return [
            'type' => AmountType::class,
            'value' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }
}
