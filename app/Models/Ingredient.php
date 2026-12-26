<?php

namespace App\Models;

use App\Enums\Unit;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Ingredient extends TenantModel
{
    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'cost_per_unit' => 'decimal:6',
            'low_stock_threshold' => 'decimal:4',
            'allergens' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function packs(): HasMany
    {
        return $this->hasMany(IngredientPack::class);
    }

    public function warehouseStock(): HasOne
    {
        return $this->hasOne(WarehouseStock::class);
    }

    public function shopStocks(): HasMany
    {
        return $this->hasMany(ShopStock::class);
    }
}
