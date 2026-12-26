<?php

namespace App\Services;

use App\Enums\Allergen;
use App\Enums\AmountType;
use App\Models\Category;
use App\Models\ComboSlot;
use App\Models\Discount;
use App\Models\MenuItem;
use App\Models\MenuSnapshot;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\ServiceFee;
use App\Models\Shop;
use App\Models\TaxRate;
use App\Support\Decimal;
use Illuminate\Support\Facades\Storage;

/**
 * Everything a till needs to sell, as plain data. Money is whole pence and percentages
 * are hundredths (20% = 2000), so PHP and JavaScript calculate with the same integers.
 */
class MenuCatalog
{
    /** @return array{hash: string, data: array<string, mixed>} */
    public function current(Shop $shop): array
    {
        $data = $this->build($shop);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $json);

        if (! MenuSnapshot::where('shop_id', $shop->id)->where('hash', $hash)->exists()) {
            MenuSnapshot::query()->toBase()->insertOrIgnore([
                'tenant_id' => $shop->tenant_id, 'shop_id' => $shop->id, 'hash' => $hash, 'data' => $json, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return ['hash' => $hash, 'data' => $data];
    }

    /** @return array<string, mixed>|null */
    public function snapshot(Shop $shop, string $hash): ?array
    {
        $json = MenuSnapshot::where('shop_id', $shop->id)->where('hash', $hash)->value('data');

        return $json === null ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function build(Shop $shop): array
    {
        $rates = TaxRate::availableTo($shop)->get();
        // The shop's own default wins over the brand's.
        $default = $rates->where('is_default', true)->sortBy(fn (TaxRate $rate) => [$rate->shop_id === null, $rate->id])->first();

        $items = MenuItem::with(['taxRate', 'recipes.ingredient', 'modifierGroups', 'comboSlots.options'])
            ->where('shop_id', $shop->id)->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('name')->get();
        $sold = $items->where('type', 'item')->pluck('id')->flip();

        return [
            'prices_include_vat' => $shop->prices_include_vat,
            'allow_pay_later' => $shop->allow_pay_later,
            'categories' => Category::where('shop_id', $shop->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')
                ->get()->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name])->all(),
            'items' => $items->map(function (MenuItem $item) use ($default, $sold) {
                $rate = $item->taxRate ?? $default;

                return [
                    'id' => $item->id,
                    'category_id' => $item->category_id,
                    'type' => $item->type,
                    'name' => $item->name,
                    'description' => $item->description,
                    'image' => $item->image_path ? Storage::disk('public')->url($item->image_path) : null,
                    'eat_in' => Decimal::toPence($item->price_eat_in),
                    'takeaway' => Decimal::toPence($item->price_takeaway),
                    'rate' => $rate ? $this->hundredths($rate->rate) : 0,
                    'tax_name' => $rate?->name,
                    'allergens' => $this->allergens($item->allergens()),
                    'groups' => $item->modifierGroups->where('is_active', true)->sortBy('pivot.sort_order')->pluck('id')->values()->all(),
                    'slots' => $item->comboSlots->sortBy('sort_order')->map(fn (ComboSlot $slot) => [
                        'id' => $slot->id,
                        'name' => $slot->name,
                        'quantity' => $slot->quantity,
                        // An item taken off sale also disappears from meals.
                        'options' => $slot->options->filter(fn ($option) => $sold->has($option->menu_item_id))->sortBy('sort_order')->map(fn ($option) => [
                            'item_id' => $option->menu_item_id, 'upcharge' => Decimal::toPence($option->upcharge), 'default' => $option->is_default,
                        ])->values()->all(),
                    ])->values()->all(),
                ];
            })->values()->all(),
            'groups' => ModifierGroup::with('modifiers.ingredient')->where('shop_id', $shop->id)->where('is_active', true)->orderBy('id')->get()
                ->map(fn (ModifierGroup $group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'min' => $group->min_select,
                    'max' => $group->max_select,
                    'modifiers' => $group->modifiers->where('is_active', true)->sortBy('sort_order')->map(fn (Modifier $modifier) => [
                        'id' => $modifier->id,
                        'name' => $modifier->name,
                        'price' => Decimal::toPence($modifier->price),
                        'action' => $modifier->action,
                        'ingredient_id' => $modifier->ingredient_id,
                        'ingredient_qty' => $modifier->ingredient_qty,
                        'allergens' => $modifier->action === 'add' ? $this->allergens($modifier->ingredient?->allergens ?? []) : [],
                    ])->values()->all(),
                ])->all(),
            'discounts' => Discount::where('shop_id', $shop->id)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Discount $discount) => ['id' => $discount->id, 'name' => $discount->name, 'type' => $discount->type->value, 'value' => $this->hundredths($discount->value)])->all(),
            'fees' => ServiceFee::availableTo($shop)->with('taxRate')->orderBy('id')->get()
                ->map(fn (ServiceFee $fee) => [
                    'id' => $fee->id, 'name' => $fee->name, 'type' => $fee->type->value, 'value' => $this->hundredths($fee->value),
                    'applies_to' => $fee->applies_to, 'automatic' => $fee->is_automatic,
                    'rate' => $this->hundredths(($fee->taxRate ?? $default)->rate ?? '0'),
                ])->all(),
        ];
    }

    /** Percentages to hundredths, pounds to pence: both are two decimal places. */
    private function hundredths(string $value): int
    {
        return Decimal::toPence($value);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function allergens(array $values): array
    {
        return array_map(fn (string $value) => Allergen::from($value)->label(), array_values($values));
    }

    /** @return array{type: AmountType, value: string} */
    public static function rule(array $row): array
    {
        return ['type' => AmountType::from($row['type']), 'value' => Decimal::fromPence($row['value'])];
    }
}
