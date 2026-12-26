<?php

namespace Tests\Feature;

use App\Enums\PurchaseStatus;
use App\Enums\TransferStatus;
use App\Enums\UserRole;
use App\Models\Ingredient;
use App\Models\IngredientPack;
use App\Models\Plan;
use App\Models\Purchase;
use App\Models\ServiceFee;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\InventoryService;
use App\Services\ReportService;
use App\Services\TenantProvisioner;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class HeadOfficeTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantProvisioner::class)->create(
            ['name' => 'Grill House', 'slug' => 'grill-house', 'is_active' => true],
            ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password'],
        );
        $this->context()->set($this->tenant);
        URL::defaults(['tenant_slug' => 'grill-house']);
        $this->owner = User::sole();
        $this->shop = $this->makeShop('CAM');
        $this->actingAs($this->owner, 'web');
    }

    private function stock(Ingredient $ingredient, string $quantity): void
    {
        app(InventoryService::class)->adjustTo(null, $ingredient, $quantity, 'Opening count', $this->owner);
    }

    public function test_every_page_renders_with_data(): void
    {
        $beef = $this->makeIngredient('Beef', cost: '0.01');
        $this->stock($beef, '500');
        app(InventoryService::class)->recordWastage($this->shop, $beef, '5', 'Dropped', $this->owner);
        $item = $this->makeMenuItem($this->shop, 'Burger');
        $this->makeOrder($this->shop, [[$item, 1, []]]);

        foreach (['dashboard', 'shops', 'staff', 'taxes', 'suppliers', 'ingredients', 'warehouse', 'warehouse?tab=history',
            'warehouse?tab=expiry', 'purchases', 'purchases/new', 'transfers', 'transfers/new', 'reports?from=2026-12-01&to=2026-12-31'] as $page) {
            $this->get("/grill-house/{$page}")->assertOk();
        }
        $this->get('/grill-house/reports?from=rubbish&shop='.$this->shop->id)->assertOk();
    }

    public function test_shop_staff_cannot_reach_head_office_or_purchasing(): void
    {
        foreach ([UserRole::ShopAdmin, UserRole::Cashier, UserRole::Kitchen] as $role) {
            $user = $this->context()->runAs($this->tenant, fn () => $this->makeUser($role, $this->shop));
            foreach (['dashboard', 'purchases', 'purchases/new', 'suppliers', 'warehouse', 'transfers/new', 'staff', 'reports'] as $page) {
                $this->actingAs($user, 'web')->get("/grill-house/{$page}")->assertForbidden();
            }
        }
    }

    public function test_shops_get_a_till_and_respect_the_plan_limit(): void
    {
        $page = Volt::test('tenant.shops')->call('edit')
            ->set('form.name', 'Leeds')->set('form.code', 'lds')->set('form.postcode', 'nonsense')
            ->call('save')->assertHasErrors('form.postcode')
            ->set('form.postcode', 'ls1 4ap')->call('save')->assertHasNoErrors();
        $leeds = Shop::where('code', 'LDS')->sole();
        $this->assertSame('LS1 4AP', $leeds->postcode);
        $this->assertSame(1, $leeds->tills()->count());

        $plan = Plan::create(['name' => 'Small', 'max_shops' => 2, 'max_users' => 1]);
        $this->tenant->update(['plan_id' => $plan->id]);
        $this->context()->set($this->tenant->fresh());
        $page->call('edit')->set('form.name', 'Third')->set('form.code', 'THR')->call('save')->assertHasErrors('form.name');
        $this->assertSame(2, Shop::count());

        Volt::test('tenant.staff')->call('edit')->set('form.name', 'New')->set('form.email', 'new@example.com')
            ->set('form.password', 'password')->set('form.pin', '1234')->set('form.shops', [(string) $this->shop->id])
            ->call('save')->assertHasErrors('form.name');
    }

    public function test_staff_accounts(): void
    {
        $page = Volt::test('tenant.staff')->call('edit')
            ->set('form.name', 'Cass')->set('form.email', 'cass@example.com')->set('form.password', 'password')
            ->call('save')->assertHasErrors(['form.shops', 'form.pin'])
            ->set('form.shops', [(string) $this->shop->id])->set('form.pin', '4321')
            ->call('save')->assertHasNoErrors();

        $cashier = User::where('email', 'cass@example.com')->sole();
        $this->assertSame(UserRole::Cashier, $cashier->role);
        $this->assertTrue(Hash::check('4321', $cashier->pin_code));
        [$salt, $hash] = explode(':', $cashier->pin_offline);
        $this->assertSame($hash, hash_pbkdf2('sha256', '4321', $salt, User::PIN_ITERATIONS, 64));
        $this->assertSame([$this->shop->id], $cashier->shops->pluck('id')->all());

        // A manager's PIN never gets the weaker offline copy.
        $page->call('edit', $cashier->id)->set('form.role', 'shop_admin')->call('save')->assertHasErrors('form.pin')
            ->set('form.pin', '9999')->call('save')->assertHasNoErrors();
        $this->assertNull($cashier->fresh()->pin_offline);

        $page->call('edit')->set('form.role', 'god')->call('save')->assertHasErrors('form.role');
        $page->call('edit', $this->owner->id)->set('form.is_active', false)->call('save')->assertHasErrors('form.role');
        $this->assertTrue($this->owner->fresh()->is_active);
    }

    public function test_tax_rates_always_keep_one_default(): void
    {
        $standard = TaxRate::where('is_default', true)->sole();
        $zero = TaxRate::where('rate', '0')->sole();
        $page = Volt::test('tenant.taxes')
            ->call('editTax', $standard->id)->set('tax.is_default', false)->call('saveTax')->assertHasErrors('tax.is_default')
            ->call('editTax', $zero->id)->set('tax.is_default', true)->call('saveTax')->assertHasNoErrors();
        $this->assertTrue($zero->fresh()->is_default);
        $this->assertFalse($standard->fresh()->is_default);

        $page->call('deleteTax', $zero->id);
        $this->assertNotNull($zero->fresh());

        $page->call('editFee')->set('fee.name', 'Service')->set('fee.value', '150')->set('fee.tax_rate_id', (string) $standard->id)
            ->call('saveFee')->assertHasErrors('fee.value')->set('fee.value', '12.5')->set('fee.is_automatic', true)
            ->call('saveFee')->assertHasNoErrors();
        $this->assertTrue(ServiceFee::sole()->is_automatic);
    }

    public function test_a_shop_edits_only_its_own_taxes(): void
    {
        $brandRate = TaxRate::where('is_default', true)->sole();
        $this->context()->setShop($this->shop);
        Volt::test('tenant.taxes')->call('editTax')->set('tax.name', 'Local')->set('tax.rate', '12.5')->call('saveTax')->assertHasNoErrors();
        $this->assertSame($this->shop->id, TaxRate::where('name', 'Local')->sole()->shop_id);

        $this->expectException(ModelNotFoundException::class);
        Volt::test('tenant.taxes')->call('editTax', $brandRate->id);
    }

    public function test_ingredient_unit_locks_once_used(): void
    {
        $page = Volt::test('tenant.ingredients')->call('edit')->set('form.name', 'Chicken')->set('form.allergens', ['milk'])
            ->call('addPack')->set('packs.0.name', 'Box 6 kg')->set('packs.0.units_per_pack', '6000')
            ->call('save')->assertHasNoErrors();
        $chicken = Ingredient::with('packs')->sole();
        $this->assertSame('6000.0000', $chicken->packs->sole()->units_per_pack);

        $this->stock($chicken, '10');
        $page->call('edit', $chicken->id)->assertSet('unitLocked', true)->set('form.unit', 'kg')->set('form.name', 'Chicken breast')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('g', $chicken->fresh()->unit->value);
        $this->assertSame('Chicken breast', $chicken->fresh()->name);
    }

    public function test_purchase_from_draft_to_warehouse(): void
    {
        $chicken = $this->makeIngredient('Chicken');
        $box = IngredientPack::create(['ingredient_id' => $chicken->id, 'name' => 'Box 6 kg', 'units_per_pack' => '6000']);
        $supplier = Supplier::create(['name' => 'Farm Foods']);

        Volt::test('tenant.purchase-form', ['purchase' => 'new'])->call('save')->assertHasErrors(['supplier_id', 'lines.0.ingredient_id'])
            ->set('supplier_id', (string) $supplier->id)
            ->set('lines.0.ingredient_id', (string) $chicken->id)->assertSet('lines.0.pack_id', (string) $box->id)
            ->set('lines.0.pack_quantity', '2')->set('lines.0.pack_cost', '30')->set('lines.0.vat_rate', '20')
            ->assertSee('£72.00')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('tenant.purchases'));

        $purchase = Purchase::sole();
        $this->assertSame(['60.00', '12.00', '72.00'], [$purchase->subtotal, $purchase->vat_amount, $purchase->total_amount]);
        $this->assertSame('PO-'.now()->format('Y').'-0001', $purchase->reference_no);
        $this->assertSame(0, WarehouseStock::where('quantity', '>', 0)->count());

        Volt::test('tenant.purchase-form', ['purchase' => (string) $purchase->id])->call('receive')->assertHasNoErrors();
        $this->assertSame(PurchaseStatus::Received, $purchase->fresh()->status);
        $this->assertSame('12000.0000', WarehouseStock::sole()->quantity);
        $this->assertSame('0.005000', $chicken->fresh()->cost_per_unit);

        // A received purchase can no longer change.
        Volt::test('tenant.purchase-form', ['purchase' => (string) $purchase->id])->set('lines.0.pack_quantity', '9')->call('save');
        $this->assertSame('12000.0000', WarehouseStock::sole()->quantity);
        $this->assertSame('60.00', $purchase->fresh()->subtotal);
        $this->assertSame('72.00', app(ReportService::class)->purchasesBySupplier('2020-01-01', '2030-01-01')->sole()->total);
    }

    public function test_transfer_from_request_to_dispatch(): void
    {
        $chicken = $this->makeIngredient('Chicken');
        $this->stock($chicken, '100');
        $form = Volt::test('tenant.transfer-form', ['transfer' => 'new'])->set('shop_id', (string) $this->shop->id)
            ->set('lines.0.ingredient_id', (string) $chicken->id)->set('lines.0.quantity', '150')
            ->call('dispatchStock')->assertNoRedirect();
        $transfer = StockTransfer::sole();
        $this->assertSame(TransferStatus::Pending, $transfer->status);
        $this->assertSame('100.0000', WarehouseStock::sole()->quantity);

        $form->set('lines.0.quantity', '40')->call('dispatchStock')->assertRedirect(route('tenant.transfers'));
        $this->assertSame(1, StockTransfer::count());
        $this->assertSame(TransferStatus::Dispatched, $transfer->fresh()->status);
        $this->assertSame('60.0000', WarehouseStock::sole()->quantity);
        $this->get('/grill-house/transfers/'.$transfer->id)->assertOk()->assertSee('Dispatched');
    }

    public function test_other_tenants_records_are_out_of_reach(): void
    {
        $other = app(TenantProvisioner::class)->create(['name' => 'Rival', 'slug' => 'rival', 'is_active' => true],
            ['name' => 'R', 'email' => 'owner@example.com', 'password' => 'secret-password']);
        [$supplier, $ingredient, $shop, $purchase] = $this->context()->runAs($other, function () {
            $supplier = Supplier::create(['name' => 'Secret Supplier']);

            return [$supplier, $this->makeIngredient('Secret sauce'), $this->makeShop('RIV'), Purchase::create([
                'supplier_id' => $supplier->id, 'reference_no' => 'PO-X', 'purchase_date' => '2026-12-01', 'subtotal' => '0', 'vat_amount' => '0', 'total_amount' => '0',
            ])];
        });
        $this->context()->set($this->tenant);
        URL::defaults(['tenant_slug' => 'grill-house']);

        Volt::test('tenant.purchase-form', ['purchase' => 'new'])->set('supplier_id', (string) $supplier->id)
            ->set('lines.0.ingredient_id', (string) $ingredient->id)->set('lines.0.pack_cost', '1')
            ->call('save')->assertHasErrors(['supplier_id', 'lines.0.ingredient_id']);
        Volt::test('tenant.staff')->call('edit')->set('form.name', 'X')->set('form.email', 'x@example.com')->set('form.password', 'password')
            ->set('form.pin', '1234')->set('form.shops', [(string) $shop->id])->call('save')->assertHasErrors('form.shops.0');

        $this->get('/grill-house/purchases/'.$purchase->id)->assertNotFound();
        $this->get('/grill-house/suppliers')->assertOk()->assertDontSee('Secret Supplier');
        $this->get('/rival/dashboard')->assertStatus(403);
    }
}
