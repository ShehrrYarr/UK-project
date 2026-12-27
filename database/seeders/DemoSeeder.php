<?php

namespace Database\Seeders;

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
use App\Services\MenuCopier;
use App\Services\PurchaseService;
use App\Services\TenantProvisioner;
use App\Services\TransferService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * A working UK burger brand on its first morning, a week ago: shops, staff, stock and the whole menu from DemoMenu.
 * Stock goes through the real services, so its history is complete. DemoOrdersSeeder then trades for a week.
 */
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
        // The stock history has to start before the first sale.
        $clock = Carbon::getTestNow();
        Carbon::setTestNow(now('Europe/London')->subDays(7)->setTime(9, 0)->utc());
        $this->stock($owner, $camden, $manchester);
        Carbon::setTestNow($clock);
        $this->menu($camden);
        $this->copier->copy($camden, $manchester);

        foreach ([$camden, $manchester] as $shop) {
            Discount::create(['shop_id' => $shop->id, 'name' => 'Student 10%', 'type' => 'percent', 'value' => '10']);
            Discount::create(['shop_id' => $shop->id, 'name' => 'Staff meal 50%', 'type' => 'percent', 'value' => '50']);
            Discount::create(['shop_id' => $shop->id, 'name' => '£2 off', 'type' => 'fixed', 'value' => '2']);
        }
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
        $number = 0;
        foreach (DemoMenu::INGREDIENTS as $ingredients) {
            foreach ($ingredients as $name => [$unit, $allergens, $pack, $size, , , , $low]) {
                $ingredient = Ingredient::create(['name' => $name, 'sku' => sprintf('ING-%03d', ++$number), 'unit' => $unit,
                    'cost_per_unit' => '0', 'low_stock_threshold' => $low, 'allergens' => $allergens]);
                IngredientPack::create(['ingredient_id' => $ingredient->id, 'name' => $pack, 'units_per_pack' => $size]);
                $this->ingredients[$name] = $ingredient;
            }
        }
    }

    /** Everything is bought into the warehouse first, then sent to the shops. */
    private function stock(User $owner, Shop $camden, Shop $manchester): void
    {
        $delivery = [];
        foreach (DemoMenu::INGREDIENTS as $supplier => $ingredients) {
            [$contact, $email, $phone, $address] = DemoMenu::SUPPLIERS[$supplier];
            $supplier = Supplier::create(['name' => $supplier, 'contact_name' => $contact, 'email' => $email, 'phone' => $phone, 'address' => $address]);
            $lines = [];
            foreach ($ingredients as $name => [, , , , $cost, $vat, $days, , $packs, $each]) {
                $lines[] = self::line($this->ingredients[$name], (string) $packs, $cost, (string) $vat, $days);
                $delivery[$this->ingredients[$name]->id] = (string) $each;
            }
            $purchase = $this->purchases->saveDraft(null, ['supplier_id' => $supplier->id, 'purchase_date' => now('Europe/London')->toDateString(), 'notes' => 'Opening order'], $lines, $owner);
            $this->inventory->receivePurchase($purchase, $owner);
        }

        foreach ([$camden, $manchester] as $shop) {
            $transfer = $this->transfers->save(null, $shop, $delivery, 'Opening stock', $owner);
            $this->inventory->dispatchTransfer($transfer, $owner);
            $this->inventory->receiveTransfer($transfer, $shop->users()->where('role', UserRole::ShopAdmin)->firstOrFail());
        }
    }

    /** @return array<string, mixed> one line of a purchase dated today */
    public static function line(Ingredient $ingredient, string $packs, string $cost, string $vat, ?int $days): array
    {
        $today = now('Europe/London');

        return [
            'ingredient_id' => $ingredient->id, 'pack_id' => IngredientPack::where('ingredient_id', $ingredient->id)->sole()->id,
            'pack_quantity' => $packs, 'pack_cost' => $cost, 'vat_rate' => $vat,
            'batch_no' => $days ? 'B'.$today->format('ymd') : null, 'expiry_date' => $days ? $today->copy()->addDays($days)->toDateString() : null,
        ];
    }

    private function menu(Shop $shop): void
    {
        foreach (['Meals', ...array_keys(DemoMenu::ITEMS)] as $i => $name) {
            Category::create(['shop_id' => $shop->id, 'name' => $name, 'sort_order' => $i]);
        }
        $groups = [];
        foreach (DemoMenu::GROUPS as $key => [$name, $min, $max, $modifiers]) {
            $groups[$key] = $this->group($shop, $name, $min, $max, $modifiers);
        }
        foreach (DemoMenu::ITEMS as $category => $dishes) {
            foreach ($dishes as $name => [$eatIn, $takeaway, , $description, $recipe, $extras]) {
                $this->item($shop, $category, $name, $eatIn, $takeaway, $recipe, array_map(fn (string $key) => $groups[$key], $extras), $description);
            }
        }
        foreach (DemoMenu::MEALS as $name => [$eatIn, $takeaway, , $description, $slots]) {
            $meal = $this->item($shop, 'Meals', $name, $eatIn, $takeaway, [], [], $description, 'combo');
            foreach ($slots as $label => [$quantity, $options]) {
                $this->slot($shop, $meal, $label, $quantity, $options);
            }
        }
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
     * @param  array<string, int>  $recipe
     * @param  list<ModifierGroup>  $groups
     */
    private function item(Shop $shop, string $category, string $name, string $eatIn, string $takeaway, array $recipe, array $groups, string $description, string $type = 'item'): MenuItem
    {
        $category = Category::where('shop_id', $shop->id)->where('name', $category)->sole();
        $item = MenuItem::create(['shop_id' => $shop->id, 'category_id' => $category->id, 'type' => $type, 'name' => $name, 'description' => $description,
            'sku' => sprintf('MENU-%03d', count($this->items) + 1), 'price_eat_in' => $eatIn, 'price_takeaway' => $takeaway, 'sort_order' => count($this->items)]);
        MenuItemRecipe::insert(array_map(fn (string $ingredient, int $quantity) => $this->row($shop) + [
            'menu_item_id' => $item->id, 'ingredient_id' => $this->ingredients[$ingredient]->id, 'quantity_required' => $quantity,
        ], array_keys($recipe), $recipe));
        foreach ($groups as $i => $group) {
            $item->modifierGroups()->attach($group->id, ['tenant_id' => $shop->tenant_id, 'shop_id' => $shop->id, 'sort_order' => $i]);
        }

        return $this->items[$name] = $item;
    }

    /** @param  array<string, string>  $options  upcharge by item name; the first is the default */
    private function slot(Shop $shop, MenuItem $meal, string $name, int $quantity, array $options): void
    {
        $slot = ComboSlot::create(['shop_id' => $shop->id, 'menu_item_id' => $meal->id, 'name' => $name, 'quantity' => $quantity, 'sort_order' => ComboSlot::count()]);
        ComboSlotOption::insert(array_map(fn (string $item, int $i) => $this->row($shop) + [
            'combo_slot_id' => $slot->id, 'menu_item_id' => $this->items[$item]->id, 'upcharge' => $options[$item], 'is_default' => $i === 0, 'sort_order' => $i,
        ], array_keys($options), range(0, count($options) - 1)));
    }

    /** @return array<string, mixed> what every row needs when many are saved at once */
    private function row(Shop $shop): array
    {
        return ['tenant_id' => $shop->tenant_id, 'shop_id' => $shop->id, 'created_at' => now(), 'updated_at' => now()];
    }
}
