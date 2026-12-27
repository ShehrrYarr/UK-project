<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\Discount;
use App\Models\Ingredient;
use App\Models\IngredientPack;
use App\Models\MenuItem;
use App\Models\MenuItemRecipe;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Plan;
use App\Models\ServiceFee;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\MenuCatalog;
use App\Services\MenuCopier;
use App\Services\OrderPricer;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\ShiftService;
use App\Services\TenantProvisioner;
use App\Services\TransferService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** A working UK burger brand. Stock goes through the real services, so its history is complete. */
class DemoSeeder extends Seeder
{
    /** @var array<string, Ingredient> */
    private array $ingredients = [];

    /** @var array<string, MenuItem> */
    private array $items = [];

    public function __construct(
        private TenantContext $context,
        private InventoryService $inventory,
        private PurchaseService $purchases,
        private TransferService $transfers,
        private MenuCopier $copier,
    ) {}

    public function run(TenantProvisioner $provisioner): void
    {
        $plan = Plan::firstOrCreate(['name' => 'Demo'], ['max_shops' => 5, 'max_users' => 50, 'online_ordering' => true, 'is_active' => false]);
        $tenant = $provisioner->create([
            'name' => 'Burger Craft UK', 'slug' => 'burger-craft-uk', 'plan_id' => $plan->id, 'vat_number' => 'GB 123 4567 82',
            'email' => 'hello@burgercraft.co.uk', 'phone' => '020 7946 0100', 'address' => "12 Example Street\nLondon", 'is_active' => true, 'is_demo' => true,
        ], ['name' => 'Olivia Owner', 'email' => 'owner@burgercraft.co.uk', 'password' => 'password']);

        $this->context->runAs($tenant, fn () => $this->seedTenant($tenant));
    }

    private function seedTenant(Tenant $tenant): void
    {
        $owner = User::sole();
        $camden = $this->shop('London Camden Branch', 'CAM', '45 Example High Street, London', 'NW1 8AB', '020 7946 0101');
        $manchester = $this->shop('Manchester Central', 'MAN', '8 Example Square, Manchester', 'M1 1AE', '0161 496 0102');

        $this->staff('Aisha Khan', 'camden.admin@burgercraft.co.uk', UserRole::ShopAdmin, '9001', $camden);
        $this->staff('Tom Hughes', 'manchester.admin@burgercraft.co.uk', UserRole::ShopAdmin, '9002', $manchester);
        $this->staff('Priya Patel', 'camden.cashier@burgercraft.co.uk', UserRole::Cashier, '1001', $camden);
        $this->staff('Jack Wilson', 'manchester.cashier@burgercraft.co.uk', UserRole::Cashier, '1002', $manchester);
        $this->staff('Kofi Mensah', 'camden.kitchen@burgercraft.co.uk', UserRole::Kitchen, null, $camden);

        $standard = TaxRate::where('rate', '20')->sole();
        ServiceFee::create(['name' => 'Service charge', 'type' => 'percent', 'value' => '10', 'applies_to' => 'eat_in', 'tax_rate_id' => $standard->id, 'is_automatic' => false]);
        ServiceFee::create(['name' => 'Bag charge', 'type' => 'fixed', 'value' => '0.10', 'applies_to' => 'takeaway', 'tax_rate_id' => $standard->id, 'is_automatic' => false]);

        $this->ingredients();
        // A week ago, so the stock history starts before the sample sales.
        Carbon::setTestNow(now()->subDays(7)->setTime(9, 0));
        $this->stock($owner, $camden, $manchester);
        Carbon::setTestNow();
        $this->menu($camden);
        $this->copier->copy($camden, $manchester);

        foreach ([$camden, $manchester] as $shop) {
            Discount::create(['shop_id' => $shop->id, 'name' => 'Student 10%', 'type' => 'percent', 'value' => '10']);
            Discount::create(['shop_id' => $shop->id, 'name' => 'Staff meal 50%', 'type' => 'percent', 'value' => '50']);
            Discount::create(['shop_id' => $shop->id, 'name' => '£2 off', 'type' => 'fixed', 'value' => '2']);
        }

        foreach ([$camden, $manchester] as $shop) {
            $this->context->set($tenant, $shop);
            $this->sales($shop);
        }
    }

    /** Six days of paid orders, sold through the same service as the till, with closed shifts. */
    private function sales(Shop $shop): void
    {
        $catalog = app(MenuCatalog::class)->current($shop);
        $items = array_column($catalog['data']['items'], null, 'name');
        $optional = array_column($catalog['data']['fees'], 'id', 'name');
        $student = array_column($catalog['data']['discounts'], 'id', 'name')['Student 10%'];
        $sauces = array_column(collect($catalog['data']['groups'])->firstWhere('name', 'Choose a sauce')['modifiers'], 'id');
        $line = fn (string $name, int $quantity = 1, array $modifiers = []) => ['item_id' => $items[$name]['id'], 'quantity' => $quantity, 'modifiers' => $modifiers];
        $meal = $line('Burger Meal') + ['choices' => array_map(fn (array $slot) => ['slot_id' => $slot['id'], 'item_id' => $slot['options'][0]['item_id']], $items['Burger Meal']['slots'])];
        $baskets = [
            [$meal], [$line('Classic Zinger Burger'), $line('Fries'), $line('Soft Drink Can')], [$line('Double Cheese Smash Burger', 2), $line('Loaded Fries')],
            [$line('Peri-Peri Chicken Wrap'), $line('Still Water')], [$line('Chicken Bites', 1, [$sauces[0]]), $line('Lemonade Can')], [$meal, $line('Chicken Bites', 1, [$sauces[2]])],
        ];

        $till = Till::where('code', 'T1')->sole();
        $till->update(['device_id' => $device = (string) Str::uuid()]);
        $cashier = $shop->users()->where('role', UserRole::Cashier)->firstOrFail();
        $shifts = app(ShiftService::class);

        $today = now('Europe/London');
        for ($day = 6; $day >= 1; $day--) {
            $time = $today->copy()->subDays($day)->setTime(11, 0);
            Carbon::setTestNow($time->copy()->utc());
            $shift = $shifts->open($till, $cashier, '100.00');

            for ($i = 0; $i < 6; $i++) {
                Carbon::setTestNow($time->copy()->addMinutes(47 + $i * 95)->utc());
                $pick = $i + $day + $shop->id;
                $type = $pick % 3 === 0 ? 'eat_in' : 'takeaway';
                $cart = ['order_type' => $type, 'items' => $baskets[$pick % 6], 'discount_id' => $pick % 5 === 0 ? $student : null,
                    'fee_ids' => $pick % 2 === 0 ? array_values($optional) : []];
                $total = app(OrderPricer::class)->price($catalog['data'], $cart)['total'];
                app(OrderService::class)->place($shop, $cart + [
                    'uuid' => (string) Str::uuid(), 'device_id' => $device, 'shift_id' => $shift->id, 'order_no' => sprintf('T1-%04d', $i + 1),
                    'menu_hash' => $catalog['hash'], 'offline' => false, 'placed_at' => now()->toIso8601String(), 'total' => $total,
                    'payments' => [$pick % 3 === 1 ? ['method' => 'cash', 'amount' => $total, 'tendered' => (int) ceil($total / 1000) * 1000] : ['method' => 'card', 'amount' => $total]],
                ], $cashier)->update(['status' => OrderStatus::Completed, 'completed_at' => now()->addMinutes(8)]);
            }

            Carbon::setTestNow($time->copy()->setTime(22, 0)->utc());
            $shifts->close($shift, $cashier, $shifts->expectedCash($shift), null);
        }

        Carbon::setTestNow();
        $till->update(['device_id' => null]); // free for the first real device
    }

    private function shop(string $name, string $code, string $address, string $postcode, string $phone): Shop
    {
        $shop = Shop::create(compact('name', 'code', 'address', 'postcode', 'phone') + ['allow_pay_later' => $code === 'CAM', 'receipt_footer' => 'Thank you for visiting!'])->refresh();
        Till::create(['shop_id' => $shop->id, 'name' => 'Front counter', 'code' => 'T1']);
        Till::create(['shop_id' => $shop->id, 'name' => 'Second till', 'code' => 'T2']);

        return $shop;
    }

    private function staff(string $name, string $email, UserRole $role, ?string $pin, Shop $shop): void
    {
        $user = new User(['name' => $name, 'email' => $email, 'password' => 'password', 'is_active' => true]);
        $user->role = $role;
        if ($pin) {
            $user->setPin($pin);
        }
        $user->save();
        $user->assignToShop($shop);
    }

    private function ingredients(): void
    {
        $rows = [
            // name, unit, warning level, allergens, pack name, pack size
            ['Chicken Breast', Unit::Gram, '3000', [], 'Box 6 kg', '6000'],
            ['Beef Patty', Unit::Piece, '40', [], 'Case of 48', '48'],
            ['Brioche Bun', Unit::Piece, '40', ['gluten', 'eggs', 'milk'], 'Tray of 48', '48'],
            ['Tortilla Wrap', Unit::Piece, '20', ['gluten'], 'Case of 72', '72'],
            ['Cheddar Slice', Unit::Piece, '50', ['milk'], 'Pack of 100', '100'],
            ['Lettuce', Unit::Gram, '500', [], 'Box 2 kg', '2000'],
            ['Tomato', Unit::Gram, '500', [], 'Box 6 kg', '6000'],
            ['Red Onion', Unit::Gram, '500', [], 'Net 5 kg', '5000'],
            ['Fries', Unit::Gram, '5000', [], 'Case 10 kg', '10000'],
            ['Mayo Sauce', Unit::Millilitre, '1000', ['eggs', 'mustard'], 'Tub 5 L', '5000'],
            ['Burger Sauce', Unit::Millilitre, '1000', ['eggs', 'mustard'], 'Tub 5 L', '5000'],
            ['Peri-Peri Sauce', Unit::Millilitre, '500', [], 'Bottle 2 L', '2000'],
            ['Cheese Sauce', Unit::Millilitre, '1000', ['milk'], 'Tub 3 L', '3000'],
            ['Cooking Oil', Unit::Millilitre, '5000', [], 'Drum 20 L', '20000'],
            ['Cola Can', Unit::Piece, '24', [], 'Case of 24', '24'],
            ['Lemonade Can', Unit::Piece, '24', [], 'Case of 24', '24'],
            ['Still Water', Unit::Piece, '24', [], 'Case of 24', '24'],
        ];
        foreach ($rows as $i => [$name, $unit, $low, $allergens, $pack, $size]) {
            $ingredient = Ingredient::create(['name' => $name, 'sku' => sprintf('ING-%03d', $i + 1), 'unit' => $unit,
                'cost_per_unit' => '0', 'low_stock_threshold' => $low, 'allergens' => $allergens]);
            IngredientPack::create(['ingredient_id' => $ingredient->id, 'name' => $pack, 'units_per_pack' => $size]);
            $this->ingredients[$name] = $ingredient;
        }
    }

    private function stock(User $owner, Shop $camden, Shop $manchester): void
    {
        $butcher = Supplier::create(['name' => 'Smithfield Meats Ltd', 'contact_name' => 'Dan Porter', 'email' => 'orders@smithfieldmeats.example', 'phone' => '020 7946 0200']);
        $wholesale = Supplier::create(['name' => 'Capital Foodservice', 'contact_name' => 'Helen Ward', 'email' => 'sales@capitalfoodservice.example', 'phone' => '020 7946 0300']);
        $today = now('Europe/London');

        // name => packs, cost per pack ex VAT, VAT rate, days until expiry
        $this->buy($butcher, $today->copy()->subDays(1)->toDateString(), $owner, [
            'Chicken Breast' => ['10', '33.00', '0', 9], 'Beef Patty' => ['12', '28.80', '0', 60],
        ]);
        $this->buy($wholesale, $today->toDateString(), $owner, [
            'Brioche Bun' => ['20', '13.44', '0', 6], 'Tortilla Wrap' => ['3', '9.36', '0', 30], 'Cheddar Slice' => ['12', '9.00', '0', 40],
            'Lettuce' => ['5', '5.60', '0', 5], 'Tomato' => ['3', '11.40', '0', 7], 'Red Onion' => ['2', '4.50', '0', 25],
            'Fries' => ['8', '14.50', '0', 200], 'Mayo Sauce' => ['4', '11.00', '0', 120], 'Burger Sauce' => ['4', '12.50', '0', 120],
            'Peri-Peri Sauce' => ['5', '8.40', '0', 150], 'Cheese Sauce' => ['5', '10.20', '0', 90], 'Cooking Oil' => ['4', '27.00', '0', 300],
            'Cola Can' => ['20', '9.60', '20', 250], 'Lemonade Can' => ['8', '9.12', '20', 250], 'Still Water' => ['8', '4.80', '20', 400],
        ]);

        $delivery = ['Chicken Breast' => '18000', 'Beef Patty' => '192', 'Brioche Bun' => '288', 'Tortilla Wrap' => '72', 'Cheddar Slice' => '400',
            'Lettuce' => '3000', 'Tomato' => '6000', 'Red Onion' => '2500', 'Fries' => '30000', 'Mayo Sauce' => '6000', 'Burger Sauce' => '6000',
            'Peri-Peri Sauce' => '3000', 'Cheese Sauce' => '4500', 'Cooking Oil' => '20000', 'Cola Can' => '144', 'Lemonade Can' => '72', 'Still Water' => '72'];
        foreach ([$camden, $manchester] as $shop) {
            $transfer = $this->transfers->save(null, $shop, $this->byId($delivery), 'Opening stock', $owner);
            $this->inventory->dispatchTransfer($transfer, $owner);
            $this->inventory->receiveTransfer($transfer, $shop->users()->where('role', UserRole::ShopAdmin)->firstOrFail());
        }

        // One delivery on its way and one request waiting, so both screens have something to act on.
        $onTheWay = $this->transfers->save(null, $camden, $this->byId(['Brioche Bun' => '96', 'Beef Patty' => '96']), 'Weekend top-up', $owner);
        $this->inventory->dispatchTransfer($onTheWay, $owner);
        $this->transfers->save(null, $manchester, $this->byId(['Fries' => '10000', 'Cola Can' => '48']), 'Running low', $manchester->users()->where('role', UserRole::ShopAdmin)->firstOrFail());
    }

    /** @param  array<string, array{string, string, string, int}>  $lines */
    private function buy(Supplier $supplier, string $date, User $owner, array $lines): void
    {
        $rows = [];
        foreach ($lines as $name => [$packs, $cost, $vat, $days]) {
            $rows[] = [
                'ingredient_id' => $this->ingredients[$name]->id,
                'pack_id' => IngredientPack::where('ingredient_id', $this->ingredients[$name]->id)->sole()->id,
                'pack_quantity' => $packs, 'pack_cost' => $cost, 'vat_rate' => $vat,
                'batch_no' => 'B'.str_replace('-', '', $date), 'expiry_date' => now('Europe/London')->addDays($days + 7)->toDateString(),
            ];
        }
        $purchase = $this->purchases->saveDraft(null, ['supplier_id' => $supplier->id, 'purchase_date' => $date, 'notes' => null], $rows, $owner);
        $this->inventory->receivePurchase($purchase, $owner);
    }

    private function menu(Shop $shop): void
    {
        $extras = $this->group($shop, 'Extras', 0, null, [
            ['Extra cheese', '0.80', 'add', 'Cheddar Slice', '1'], ['Extra beef patty', '2.00', 'add', 'Beef Patty', '1'],
        ]);
        $remove = $this->group($shop, 'Leave out', 0, null, [
            ['No onions', '0', 'remove', 'Red Onion', null], ['No lettuce', '0', 'remove', 'Lettuce', null], ['No tomato', '0', 'remove', 'Tomato', null],
        ]);
        $sauce = $this->group($shop, 'Choose a sauce', 1, 1, [
            ['Mayo', '0', 'add', 'Mayo Sauce', '15'], ['Burger sauce', '0', 'add', 'Burger Sauce', '15'], ['Spicy peri-peri', '0.30', 'add', 'Peri-Peri Sauce', '15'],
        ]);

        // [category, name, eat-in, takeaway, recipe, modifier groups, description]
        $this->item($shop, 'Burgers', 'Classic Zinger Burger', '7.50', '6.95',
            ['Brioche Bun' => '1', 'Chicken Breast' => '150', 'Cheddar Slice' => '1', 'Lettuce' => '20', 'Mayo Sauce' => '15'], [$extras, $remove], 'Crispy chicken breast, cheddar, lettuce and mayo.');
        $this->item($shop, 'Burgers', 'Double Cheese Smash Burger', '8.95', '8.45',
            ['Brioche Bun' => '1', 'Beef Patty' => '2', 'Cheddar Slice' => '2', 'Red Onion' => '15', 'Tomato' => '30', 'Burger Sauce' => '20'], [$extras, $remove], 'Two smashed beef patties with double cheddar.');
        $this->item($shop, 'Wraps', 'Peri-Peri Chicken Wrap', '7.25', '6.75',
            ['Tortilla Wrap' => '1', 'Chicken Breast' => '130', 'Lettuce' => '25', 'Tomato' => '25', 'Red Onion' => '10', 'Peri-Peri Sauce' => '20'], [$remove], 'Grilled chicken with peri-peri sauce.');
        $this->item($shop, 'Sides', 'Fries', '3.00', '2.75', ['Fries' => '180', 'Cooking Oil' => '15'], [], 'Skin-on fries.');
        $this->item($shop, 'Sides', 'Loaded Fries', '4.95', '4.50', ['Fries' => '220', 'Cheese Sauce' => '60', 'Red Onion' => '10', 'Cooking Oil' => '20'], [], 'Fries with cheese sauce and red onion.');
        $this->item($shop, 'Sides', 'Chicken Bites', '4.50', '4.25', ['Chicken Breast' => '120', 'Cooking Oil' => '20'], [$sauce], 'Six bites with a sauce of your choice.');
        $this->item($shop, 'Drinks', 'Soft Drink Can', '1.60', '1.50', ['Cola Can' => '1'], [], 'Cola, 330 ml.');
        $this->item($shop, 'Drinks', 'Lemonade Can', '1.60', '1.50', ['Lemonade Can' => '1'], [], '330 ml.');
        $this->item($shop, 'Drinks', 'Still Water', '1.30', '1.20', ['Still Water' => '1'], [], '500 ml.');

        $meal = $this->item($shop, 'Meals', 'Burger Meal', '11.50', '10.75', [], [], 'Any burger with a side and a drink.', 'combo');
        $this->slot($shop, $meal, 'Pick a burger', ['Classic Zinger Burger' => '0', 'Double Cheese Smash Burger' => '1.50', 'Peri-Peri Chicken Wrap' => '0']);
        $this->slot($shop, $meal, 'Pick a side', ['Fries' => '0', 'Loaded Fries' => '1.50']);
        $this->slot($shop, $meal, 'Pick a drink', ['Soft Drink Can' => '0', 'Lemonade Can' => '0', 'Still Water' => '0']);
    }

    /** @param  list<array{string, string, string, string, ?string}>  $modifiers */
    private function group(Shop $shop, string $name, int $min, ?int $max, array $modifiers): ModifierGroup
    {
        $group = ModifierGroup::create(['shop_id' => $shop->id, 'name' => $name, 'min_select' => $min, 'max_select' => $max, 'sort_order' => ModifierGroup::count()]);
        foreach ($modifiers as $i => [$label, $price, $action, $ingredient, $quantity]) {
            Modifier::create(['shop_id' => $shop->id, 'modifier_group_id' => $group->id, 'name' => $label, 'price' => $price, 'action' => $action,
                'ingredient_id' => $this->ingredients[$ingredient]->id, 'ingredient_qty' => $quantity, 'sort_order' => $i]);
        }

        return $group;
    }

    /**
     * @param  array<string, string>  $recipe
     * @param  list<ModifierGroup>  $groups
     */
    private function item(Shop $shop, string $category, string $name, string $eatIn, string $takeaway, array $recipe, array $groups, string $description, string $type = 'item'): MenuItem
    {
        $category = Category::firstOrCreate(['shop_id' => $shop->id, 'name' => $category], ['sort_order' => Category::count()]);
        $item = MenuItem::create(['shop_id' => $shop->id, 'category_id' => $category->id, 'type' => $type, 'name' => $name, 'description' => $description,
            'sku' => sprintf('MENU-%03d', count($this->items) + 1), 'price_eat_in' => $eatIn, 'price_takeaway' => $takeaway, 'sort_order' => count($this->items)]);
        foreach ($recipe as $ingredient => $quantity) {
            MenuItemRecipe::create(['shop_id' => $shop->id, 'menu_item_id' => $item->id, 'ingredient_id' => $this->ingredients[$ingredient]->id, 'quantity_required' => $quantity]);
        }
        foreach ($groups as $i => $group) {
            $item->modifierGroups()->attach($group->id, ['tenant_id' => $shop->tenant_id, 'shop_id' => $shop->id, 'sort_order' => $i]);
        }

        return $this->items[$name] = $item;
    }

    /** @param  array<string, string>  $options  upcharge by item name; the first is the default */
    private function slot(Shop $shop, MenuItem $meal, string $name, array $options): void
    {
        $slot = ComboSlot::create(['shop_id' => $shop->id, 'menu_item_id' => $meal->id, 'name' => $name, 'quantity' => 1, 'sort_order' => ComboSlot::count()]);
        foreach (array_keys($options) as $i => $item) {
            ComboSlotOption::create(['shop_id' => $shop->id, 'combo_slot_id' => $slot->id, 'menu_item_id' => $this->items[$item]->id,
                'upcharge' => $options[$item], 'is_default' => $i === 0, 'sort_order' => $i]);
        }
    }

    /**
     * @param  array<string, string>  $quantities  by ingredient name
     * @return array<int, string>
     */
    private function byId(array $quantities): array
    {
        return collect($quantities)->mapWithKeys(fn ($quantity, $name) => [$this->ingredients[$name]->id => $quantity])->all();
    }
}
