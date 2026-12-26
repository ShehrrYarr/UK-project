<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Enums\TransferStatus;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Exceptions\InvalidMenuOperation;
use App\Models\Category;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\MenuItem;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\MenuCopier;
use App\Services\TenantProvisioner;
use App\Services\TransferService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class ShopAdminTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private Shop $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantProvisioner::class)->create(
            ['name' => 'Grill House', 'slug' => 'grill-house', 'is_active' => true],
            ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password'],
        );
        $this->context()->set($this->tenant);
        $this->shop = $this->makeShop('CAM');
        $this->other = $this->makeShop('MAN');
        $this->admin = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        $this->enter($this->shop);
        $this->actingAs($this->admin, 'web');
    }

    private function enter(Shop $shop): void
    {
        $this->context()->set($this->tenant, $shop);
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $shop->id]);
    }

    public function test_every_page_renders_and_is_limited_to_managers_of_this_shop(): void
    {
        $beef = $this->makeIngredient('Beef', cost: '0.01');
        $item = $this->makeMenuItem($this->shop, 'Burger', [$beef->id => '100']);
        app(InventoryService::class)->adjustTo($this->shop, $beef, '50', 'Count', $this->admin);
        ModifierGroup::create(['name' => 'Extras']);
        $pages = ['dashboard', 'menu', 'menu/new', "menu/{$item->id}", 'modifiers', 'discounts', 'stock', 'stock?tab=history', 'stock?lowOnly=1', 'transfers', 'staff', 'taxes', 'settings'];

        foreach ($pages as $page) {
            $this->get("/grill-house/shops/{$this->shop->id}/{$page}")->assertOk();
        }
        foreach (['dashboard', 'menu', 'stock'] as $page) {
            $this->get("/grill-house/shops/{$this->other->id}/{$page}")->assertForbidden();
        }
        $this->context()->set($this->tenant);
        $cashier = $this->makeUser(UserRole::Cashier, $this->shop);
        foreach (['dashboard', 'menu', 'stock', 'transfers', 'settings', 'taxes'] as $page) {
            $this->actingAs($cashier, 'web')->get("/grill-house/shops/{$this->shop->id}/{$page}")->assertForbidden();
        }
    }

    public function test_recipe_builder_converts_units_and_shows_cost_and_margin(): void
    {
        Storage::fake('public');
        $chicken = $this->makeIngredient('Chicken', Unit::Kilogram, '6');
        $bun = $this->makeIngredient('Bun', Unit::Piece, '0.30');
        $category = Category::create(['name' => 'Burgers']);

        // 150 g at £6/kg = £0.90, plus a £0.30 bun = £1.20. £7.20 inc VAT = £6.00 net, so 80% margin.
        $page = Volt::test('shop.menu-item', ['item' => 'new'])
            ->set('form.name', 'Zinger')->set('form.category_id', (string) $category->id)->set('form.price_eat_in', '7.20')->set('form.price_takeaway', '6.00')
            ->call('addIngredient')->set('recipe.0.ingredient_id', (string) $chicken->id)->assertSet('recipe.0.unit', 'kg')
            ->set('recipe.0.unit', 'g')->set('recipe.0.quantity', '150')
            ->call('addIngredient')->set('recipe.1.ingredient_id', (string) $bun->id)->set('recipe.1.quantity', '1')
            ->assertSee('£1.20')->assertSee('80.0%')->assertSee('76.0%')
            ->set('image', UploadedFile::fake()->image('zinger.jpg'));

        $page->set('recipe.0.quantity', '0.01')->call('save')->assertHasErrors('recipe.0.quantity');
        $page->set('recipe.0.quantity', '150')->call('save')->assertHasNoErrors()->assertRedirect(route('shop.menu'));

        $item = MenuItem::with('recipes')->sole();
        $this->assertSame('0.1500', $item->recipes->firstWhere('ingredient_id', $chicken->id)->quantity_required);
        Storage::disk('public')->assertExists($item->image_path);
        $this->assertSame($this->shop->id, $item->shop_id);
    }

    public function test_meals_need_choices_and_only_from_this_shop(): void
    {
        $burger = $this->makeMenuItem($this->shop, 'Burger');
        $foreign = $this->context()->runAs($this->tenant, fn () => $this->makeMenuItem($this->other, 'Foreign'));
        $page = Volt::test('shop.menu-item', ['item' => 'new'])
            ->set('form.name', 'Meal')->set('form.type', 'combo')->set('form.category_id', (string) $burger->category_id)
            ->set('form.price_eat_in', '9')->set('form.price_takeaway', '9')->call('save')->assertHasErrors('slots')
            ->call('addSlot')->set('slots.0.name', 'Pick')->set('slots.0.options.0.menu_item_id', (string) $foreign->id)
            ->call('save')->assertHasErrors('slots.0.options.0.menu_item_id');
        $page->set('slots.0.options.0.menu_item_id', (string) $burger->id)->call('save')->assertHasNoErrors();
        $this->assertSame(1, ComboSlotOption::count());

        // The burger is now part of a meal, so it cannot be deleted.
        Volt::test('shop.menu')->call('delete', $burger->id);
        $this->assertNotNull($burger->fresh());
    }

    public function test_modifier_groups(): void
    {
        $onion = $this->makeIngredient('Onion');
        Volt::test('shop.modifiers')->call('edit')->set('form.name', 'Leave out')->set('form.min_select', '2')->set('form.max_select', '1')
            ->set('rows.0.name', 'No onion')->set('rows.0.action', 'remove')
            ->call('save')->assertHasErrors(['form.max_select', 'rows', 'rows.0.ingredient_id'])
            ->set('form.min_select', '0')->set('rows.0.ingredient_id', (string) $onion->id)->call('save')->assertHasNoErrors();
        $modifier = Modifier::sole();
        $this->assertSame('remove', $modifier->action);
        $this->assertNull($modifier->ingredient_qty);
    }

    public function test_wastage_and_stock_counts(): void
    {
        $oil = $this->makeIngredient('Oil', Unit::Millilitre, '0.002');
        app(InventoryService::class)->adjustTo($this->shop, $oil, '5000', 'Count', $this->admin);
        $page = Volt::test('shop.stock')->call('logWaste')->assertHasErrors(['waste.ingredient_id', 'waste.reason'])
            ->set('waste.ingredient_id', (string) $oil->id)->assertSet('waste.unit', 'ml')
            ->set('waste.unit', 'L')->set('waste.quantity', '1.5')->set('waste.reason', 'Spoiled')->call('logWaste')->assertHasNoErrors();
        $this->assertSame('3500.0000', ShopStock::sole()->quantity);
        $row = StockMovement::where('type', StockMovementType::Wastage)->sole();
        $this->assertSame(['-1500.0000', 'Spoiled', $this->admin->id], [$row->quantity_change, $row->notes, $row->created_by]);

        $page->call('editCount', ShopStock::sole()->id)->set('count.quantity', '3400')->call('saveCount')->assertHasErrors('count.reason')
            ->set('count.reason', 'Weekly count')->set('count.threshold', '4000')->call('saveCount')->assertHasNoErrors();
        $this->assertSame('3400.0000', ShopStock::sole()->quantity);
        $this->assertTrue(ShopStock::with('ingredient')->sole()->isLow());
    }

    public function test_deliveries_can_be_received_short_or_rejected_and_stock_requested(): void
    {
        $bun = $this->makeIngredient('Bun', Unit::Piece);
        $inventory = app(InventoryService::class);
        $inventory->adjustTo(null, $bun, '200', 'Count', $this->admin);
        $send = fn () => $inventory->dispatchTransfer(app(TransferService::class)->save(null, $this->shop, [$bun->id => '50'], null, $this->admin), $this->admin);

        $first = $send();
        $itemId = $first->items()->sole()->id;
        $page = Volt::test('shop.transfers')->call('show', $first->id)->set("received.{$itemId}", '60')->call('receive');
        $this->assertSame(TransferStatus::Dispatched, $first->fresh()->status);
        $page->set("received.{$itemId}", '46')->call('receive')->assertHasNoErrors();
        $this->assertSame('46.0000', ShopStock::sole()->quantity);
        $this->assertSame('4.0000', $first->items()->sole()->shortage());

        $second = $send();
        $page->call('show', $second->id)->call('reject')->assertHasErrors('reason')->set('reason', 'Wrong order')->call('reject')->assertHasNoErrors();
        $this->assertSame(TransferStatus::Rejected, $second->fresh()->status);
        $this->assertSame('46.0000', ShopStock::sole()->quantity);

        $page->call('newRequest')->set('lines.0.ingredient_id', (string) $bun->id)->set('lines.0.quantity', '30')->call('request')->assertHasNoErrors();
        $this->assertSame(TransferStatus::Pending, StockTransfer::latest('id')->first()->status);
    }

    public function test_another_shops_records_cannot_be_opened(): void
    {
        $foreign = $this->context()->runAs($this->tenant, fn () => $this->makeMenuItem($this->other, 'Foreign'));
        $this->get("/grill-house/shops/{$this->shop->id}/menu/{$foreign->id}")->assertNotFound();
        $this->expectException(ModelNotFoundException::class);
        Volt::test('shop.menu')->call('toggle', $foreign->id);
    }

    public function test_copying_a_menu_makes_an_independent_copy(): void
    {
        $cheese = $this->makeIngredient('Cheese');
        $rate = TaxRate::create(['shop_id' => $this->shop->id, 'name' => 'Local', 'rate' => '5']);
        $burger = $this->makeMenuItem($this->shop, 'Burger', [$cheese->id => '20'], ['sku' => 'B1', 'tax_rate_id' => $rate->id]);
        $group = ModifierGroup::create(['name' => 'Extras', 'max_select' => 2]);
        Modifier::create(['modifier_group_id' => $group->id, 'name' => 'Extra cheese', 'price' => '0.80', 'ingredient_id' => $cheese->id, 'ingredient_qty' => '20']);
        $burger->modifierGroups()->attach($group->id, ['tenant_id' => $this->tenant->id, 'shop_id' => $this->shop->id]);
        $meal = $this->makeMenuItem($this->shop, 'Meal', [], ['type' => 'combo']);
        $slot = ComboSlot::create(['menu_item_id' => $meal->id, 'name' => 'Pick']);
        ComboSlotOption::create(['combo_slot_id' => $slot->id, 'menu_item_id' => $burger->id, 'is_default' => true]);

        $this->assertSame(2, app(MenuCopier::class)->copy($this->shop, $this->other));

        $this->enter($this->other);
        $copy = MenuItem::with(['recipes', 'modifierGroups.modifiers', 'taxRate'])->where('name', 'Burger')->sole();
        $this->assertNotSame($burger->id, $copy->id);
        $this->assertSame('20.0000', $copy->recipes->sole()->quantity_required);
        $this->assertSame('Extra cheese', $copy->modifierGroups->sole()->modifiers->sole()->name);
        $this->assertSame(['5.00', $this->other->id], [$copy->taxRate->rate, $copy->taxRate->shop_id]);
        $this->assertSame($copy->id, ComboSlotOption::sole()->menu_item_id);
        $copy->update(['price_takeaway' => '99']);
        $this->assertSame('5.50', $this->context()->runAs($this->tenant, fn () => $burger->fresh()->price_takeaway));

        $this->expectException(InvalidMenuOperation::class);
        app(MenuCopier::class)->copy($this->shop, $this->other);
    }

    public function test_settings_and_tills(): void
    {
        Volt::test('shop.settings')->set('settings.prices_include_vat', false)->set('settings.receipt_footer', 'Ta!')->call('saveSettings')->assertHasNoErrors()
            ->call('edit')->set('till.name', 'Front')->set('till.code', 't-1')->call('saveTill')->assertHasErrors('till.code')
            ->set('till.code', 't1')->call('saveTill')->assertHasNoErrors();
        $this->assertFalse($this->shop->fresh()->prices_include_vat);
        $this->assertSame('T1', Till::sole()->code);
    }
}
