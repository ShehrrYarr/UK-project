<?php

namespace Tests;

use App\Enums\Unit;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait BuildsTenants
{
    protected function context(): TenantContext
    {
        return app(TenantContext::class);
    }

    protected function makeTenant(string $slug): Tenant
    {
        return Tenant::create(['name' => Str::headline($slug), 'slug' => $slug, 'is_active' => true]);
    }

    protected function makeShop(string $code = 'CAM', array $attributes = []): Shop
    {
        return Shop::create(['name' => "Shop {$code}", 'code' => $code] + $attributes)->refresh();
    }

    protected function makeUser(UserRole $role, ?Shop $shop = null, array $attributes = []): User
    {
        $user = User::factory()->role($role)->create($attributes);
        if ($shop) {
            $user->assignToShop($shop);
        }

        return $user;
    }

    protected function makeIngredient(string $name, Unit $unit = Unit::Gram, string $cost = '0'): Ingredient
    {
        return Ingredient::create(['name' => $name, 'unit' => $unit, 'cost_per_unit' => $cost])->refresh();
    }

    /** @param  array<int, string>  $recipe  quantity by ingredient id */
    protected function makeMenuItem(Shop $shop, string $name, array $recipe = [], array $attributes = []): MenuItem
    {
        $category = Category::firstOrCreate(['shop_id' => $shop->id, 'name' => 'Food']);
        $item = MenuItem::create($attributes + [
            'shop_id' => $shop->id, 'category_id' => $category->id, 'name' => $name,
            'price_eat_in' => '6.00', 'price_takeaway' => '5.50',
        ])->refresh();

        foreach ($recipe as $ingredientId => $quantity) {
            $item->recipes()->create(['shop_id' => $shop->id, 'ingredient_id' => $ingredientId, 'quantity_required' => $quantity]);
        }

        return $item;
    }

    /** @param  list<array{MenuItem, int, array}>  $lines */
    protected function makeOrder(Shop $shop, array $lines, array $attributes = []): Order
    {
        $order = Order::create($attributes + [
            'shop_id' => $shop->id, 'client_uuid' => (string) Str::uuid(), 'order_no' => Str::random(8),
            'business_date' => '2026-12-27', 'order_type' => 'takeaway', 'prices_include_vat' => true,
            'subtotal' => '6.00', 'net_amount' => '5.00', 'vat_amount' => '1.00', 'total_amount' => '6.00',
            'placed_at' => now(),
        ])->refresh();

        foreach ($lines as [$item, $quantity, $modifiers]) {
            $order->items()->create([
                'shop_id' => $shop->id, 'menu_item_id' => $item->id, 'item_name' => $item->name, 'quantity' => $quantity,
                'unit_price' => '6.00', 'tax_rate' => '20', 'net_amount' => '5.00', 'vat_amount' => '1.00',
                'line_total' => '6.00', 'modifiers_json' => $modifiers,
            ]);
        }

        return $order;
    }
}
