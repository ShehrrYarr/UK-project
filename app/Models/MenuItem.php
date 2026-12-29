<?php

namespace App\Models;

use App\Enums\OrderType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MenuItem extends ShopModel
{
    use SoftDeletes;

    /** The lists customers see before the rest of the online menu. The place in each is in "{key}_rank". */
    public const HIGHLIGHTS = ['liked' => 'Most liked', 'featured' => 'Featured'];

    public const MAX_HIGHLIGHTS = 8;

    protected function casts(): array
    {
        return [
            'price_eat_in' => 'decimal:2',
            'price_takeaway' => 'decimal:2',
            'price_online' => 'decimal:2',
            'is_online' => 'boolean',
            'is_on_tv' => 'boolean',
            'is_on_kiosk' => 'boolean',
            'liked_rank' => 'integer',
            'featured_rank' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(MenuItemRecipe::class);
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'menu_item_modifier_group')->withPivot('sort_order');
    }

    public function comboSlots(): HasMany
    {
        return $this->hasMany(ComboSlot::class);
    }

    public function isCombo(): bool
    {
        return $this->type === 'combo';
    }

    public function priceFor(OrderType $orderType): string
    {
        return $orderType === OrderType::EatIn ? $this->price_eat_in : $this->price_takeaway;
    }

    /** Ingredient cost of one unit, ex VAT. */
    public function foodCost(): string
    {
        return $this->recipes->loadMissing('ingredient')->reduce(
            fn (string $sum, MenuItemRecipe $line) => bcadd($sum, bcmul($line->quantity_required, $line->ingredient->cost_per_unit, 10), 10),
            '0',
        );
    }

    /** @return list<string> allergen values found in the recipe */
    public function allergens(): array
    {
        return $this->recipes->loadMissing('ingredient')
            ->flatMap(fn (MenuItemRecipe $line) => $line->ingredient->allergens ?? [])
            ->unique()->sort()->values()->all();
    }
}
