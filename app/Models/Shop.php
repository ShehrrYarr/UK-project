<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Shop extends TenantModel
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'prices_include_vat' => 'boolean',
            'allow_pay_later' => 'boolean',
            'block_out_of_stock' => 'boolean',
            'is_active' => 'boolean',
            'prep_minutes' => 'integer',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'shop_user')->withTimestamps();
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ShopStock::class);
    }

    public function menuItems(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    public function tills(): HasMany
    {
        return $this->hasMany(Till::class);
    }
}
