<?php

namespace App\Models;

class DeliveryArea extends ShopModel
{
    protected function casts(): array
    {
        return ['max_miles' => 'decimal:1', 'fee' => 'decimal:2', 'min_order' => 'decimal:2'];
    }
}
