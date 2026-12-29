<?php

namespace App\Services;

use App\Exceptions\InvalidMenuOperation;
use App\Models\Category;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\MenuItem;
use App\Models\MenuItemRecipe;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Shop;
use App\Models\TaxRate;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Copies one shop's whole menu into a shop that has none. The copies are then independent. */
class MenuCopier
{
    public function __construct(private TenantContext $context) {}

    public function copy(Shop $from, Shop $to): int
    {
        // No shop in the context, because this reads one shop and writes to another.
        return $this->context->runAs($this->context->tenant(), fn () => DB::transaction(function () use ($from, $to) {
            Shop::lockForUpdate()->findOrFail($to->id);

            if ($from->is($to) || MenuItem::where('shop_id', $to->id)->exists() || ModifierGroup::where('shop_id', $to->id)->exists()) {
                throw new InvalidMenuOperation('A menu can only be copied into a shop that has no menu yet.');
            }

            $categories = [];
            foreach (Category::where('shop_id', $from->id)->get() as $category) {
                $categories[$category->id] = Category::firstOrCreate(
                    ['shop_id' => $to->id, 'name' => $category->name],
                    $category->only(['description', 'image_path', 'sort_order', 'is_active']),
                )->id;
            }

            $groups = [];
            foreach (ModifierGroup::with('modifiers')->where('shop_id', $from->id)->get() as $group) {
                $groups[$group->id] = ModifierGroup::create(['shop_id' => $to->id] + $group->only(['name', 'min_select', 'max_select', 'sort_order', 'is_active']))->id;
                foreach ($group->modifiers as $modifier) {
                    Modifier::create(['shop_id' => $to->id, 'modifier_group_id' => $groups[$group->id]]
                        + $modifier->only(['ingredient_id', 'name', 'price', 'action', 'ingredient_qty', 'sort_order', 'is_active']));
                }
            }

            $items = MenuItem::with(['recipes', 'modifierGroups', 'comboSlots.options', 'taxRate'])->where('shop_id', $from->id)->get();
            // Rows that nothing else points at are saved together, because a menu can have hundreds of them.
            $row = ['tenant_id' => $to->tenant_id, 'shop_id' => $to->id, 'created_at' => now(), 'updated_at' => now()];
            $copies = $recipes = $options = [];
            foreach ($items as $item) {
                $copy = MenuItem::create([
                    'shop_id' => $to->id, 'category_id' => $categories[$item->category_id], 'tax_rate_id' => $this->taxRateFor($item->taxRate, $to),
                ] + $item->only(['type', 'name', 'sku', 'description', 'image_path', 'price_eat_in', 'price_takeaway', 'price_online', 'is_online', 'is_on_tv', 'is_on_kiosk', 'liked_rank', 'featured_rank', 'sort_order', 'is_active']));
                $copies[$item->id] = $copy->id;

                $recipes[] = $item->recipes->map(fn ($line) => $row + ['menu_item_id' => $copy->id] + $line->only(['ingredient_id', 'quantity_required']))->all();
                foreach ($item->modifierGroups as $group) {
                    $copy->modifierGroups()->attach($groups[$group->id], ['tenant_id' => $to->tenant_id, 'shop_id' => $to->id, 'sort_order' => $group->pivot->sort_order]);
                }
            }

            // After every item exists, because slots point at other items.
            foreach ($items as $item) {
                foreach ($item->comboSlots as $slot) {
                    $newSlot = ComboSlot::create(['shop_id' => $to->id, 'menu_item_id' => $copies[$item->id]] + $slot->only(['name', 'quantity', 'sort_order']));
                    foreach ($slot->options as $option) {
                        if (isset($copies[$option->menu_item_id])) {
                            $options[] = $row + ['combo_slot_id' => $newSlot->id, 'menu_item_id' => $copies[$option->menu_item_id]] + $option->only(['upcharge', 'is_default', 'sort_order']);
                        }
                    }
                }
            }

            MenuItemRecipe::insert(array_merge(...$recipes));
            ComboSlotOption::insert($options);

            return count($copies);
        }));
    }

    /** A rate the source shop made for itself is recreated, so the VAT charged stays the same. */
    private function taxRateFor(?TaxRate $rate, Shop $to): ?int
    {
        if ($rate === null || $rate->shop_id === null) {
            return $rate?->id;
        }

        return TaxRate::firstOrCreate(['shop_id' => $to->id, 'name' => $rate->name, 'rate' => $rate->rate], ['is_active' => $rate->is_active])->id;
    }
}
