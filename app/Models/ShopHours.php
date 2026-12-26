<?php

namespace App\Models;

class ShopHours extends ShopModel
{
    protected $table = 'shop_hours';

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
