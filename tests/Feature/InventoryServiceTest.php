<?php

namespace Tests\Feature;

use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Enums\TransferStatus;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidStockOperation;
use App\Models\Ingredient;
use App\Models\Purchase;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\InventoryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\BuildsTenants;
use Tests\TestCase;

class InventoryServiceTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private InventoryService $inventory;

    private Shop $shop;

    private User $owner;

    private Ingredient $chicken;

    private Ingredient $onion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context()->set($this->makeTenant('brand-a'));
        $this->inventory = app(InventoryService::class);
        $this->shop = $this->makeShop();
        $this->owner = $this->makeUser(UserRole::SuperAdmin);
        $this->chicken = $this->makeIngredient('Chicken');
        $this->onion = $this->makeIngredient('Onion');
    }

    protected function assertPostConditions(): void
    {
        // Whatever a test did, every balance must equal the sum of its ledger.
        foreach (WarehouseStock::all() as $stock) {
            $this->assertSame($stock->quantity, bcadd((string) StockMovement::whereNull('shop_id')->where('ingredient_id', $stock->ingredient_id)->sum('quantity_change'), '0', 4));
        }
        foreach (ShopStock::all() as $stock) {
            $this->assertSame($stock->quantity, bcadd((string) StockMovement::where('shop_id', $stock->shop_id)->where('ingredient_id', $stock->ingredient_id)->sum('quantity_change'), '0', 4));
        }
        parent::assertPostConditions();
    }

    private function purchase(Ingredient $ingredient, string $quantity, string $unitCost): Purchase
    {
        $supplier = Supplier::firstOrCreate(['name' => 'Smithfield']);
        $purchase = Purchase::create(['supplier_id' => $supplier->id, 'reference_no' => 'PO-'.uniqid(), 'purchase_date' => '2026-12-27'])->refresh();
        $purchase->items()->create([
            'ingredient_id' => $ingredient->id, 'pack_quantity' => $quantity, 'pack_cost' => $unitCost,
            'quantity' => $quantity, 'unit_cost' => $unitCost, 'line_total' => '0',
        ]);

        return $this->inventory->receivePurchase($purchase, $this->owner);
    }

    private function transfer(Ingredient $ingredient, string $quantity): StockTransfer
    {
        $transfer = StockTransfer::create(['shop_id' => $this->shop->id, 'transfer_no' => 'TR-'.uniqid()])->refresh();
        $transfer->items()->create(['ingredient_id' => $ingredient->id, 'quantity' => $quantity]);

        return $transfer;
    }

    private function warehouse(Ingredient $ingredient): string
    {
        return WarehouseStock::where('ingredient_id', $ingredient->id)->value('quantity');
    }

    private function inShop(Ingredient $ingredient): string
    {
        return ShopStock::where('ingredient_id', $ingredient->id)->value('quantity');
    }

    public function test_purchases_add_stock_and_average_the_cost(): void
    {
        $this->purchase($this->chicken, '6000', '0.005');
        $purchase = $this->purchase($this->chicken, '2000', '0.009');

        $this->assertSame(PurchaseStatus::Received, $purchase->status);
        $this->assertSame('8000.0000', $this->warehouse($this->chicken));
        // (6000 x 0.005 + 2000 x 0.009) / 8000
        $this->assertSame('0.006000', $this->chicken->fresh()->cost_per_unit);

        $this->expectException(InvalidStockOperation::class);
        $this->inventory->receivePurchase($purchase, $this->owner);
    }

    public function test_transfer_is_dispatched_and_received_with_a_shortage(): void
    {
        $this->purchase($this->chicken, '1000', '0.005');
        $transfer = $this->inventory->dispatchTransfer($this->transfer($this->chicken, '400'), $this->owner);
        $this->assertSame('600.0000', $this->warehouse($this->chicken));

        $item = $transfer->items()->first();
        $transfer = $this->inventory->receiveTransfer($transfer, $this->owner, [$item->id => '390']);

        $this->assertSame(TransferStatus::Received, $transfer->status);
        $this->assertSame('390.0000', $this->inShop($this->chicken));
        $this->assertSame('10.0000', $item->fresh()->shortage());

        $this->expectException(InvalidStockOperation::class);
        $this->inventory->receiveTransfer($transfer, $this->owner);
    }

    public function test_rejected_delivery_returns_to_the_warehouse(): void
    {
        $this->purchase($this->chicken, '1000', '0.005');
        $transfer = $this->inventory->dispatchTransfer($this->transfer($this->chicken, '400'), $this->owner);
        $this->inventory->rejectTransfer($transfer, $this->owner, 'Too warm');

        $this->assertSame('1000.0000', $this->warehouse($this->chicken));
        $this->assertSame(0, ShopStock::count());
    }

    public function test_dispatch_needs_enough_warehouse_stock_and_changes_nothing_when_refused(): void
    {
        $this->purchase($this->chicken, '100', '0.005');
        $transfer = $this->transfer($this->chicken, '101');

        try {
            $this->inventory->dispatchTransfer($transfer, $this->owner);
            $this->fail('Dispatch should have been refused.');
        } catch (InsufficientStockException $e) {
            $this->assertSame(['Chicken'], $e->ingredients);
        }

        $this->assertSame('100.0000', $this->warehouse($this->chicken));
        $this->assertSame(TransferStatus::Pending, $transfer->fresh()->status);
    }

    public function test_cannot_receive_more_than_was_sent(): void
    {
        $this->purchase($this->chicken, '100', '0.005');
        $transfer = $this->inventory->dispatchTransfer($this->transfer($this->chicken, '50'), $this->owner);

        $this->expectException(InvalidStockOperation::class);
        $this->inventory->receiveTransfer($transfer, $this->owner, [$transfer->items()->first()->id => '51']);
    }

    public function test_a_sale_deducts_the_recipe_with_modifiers_once(): void
    {
        $burger = $this->makeMenuItem($this->shop, 'Zinger', [$this->chicken->id => '150', $this->onion->id => '10']);
        $order = $this->makeOrder($this->shop, [
            [$burger, 2, [['action' => 'remove', 'ingredient_id' => $this->onion->id]]],
            [$burger, 1, [['action' => 'add', 'ingredient_id' => $this->chicken->id, 'ingredient_qty' => '50', 'quantity' => 2]]],
        ]);

        $this->inventory->deductForOrder($order);
        $this->inventory->deductForOrder($order);

        // 2 x 150 + (150 + 2 x 50); onions only on the second line.
        $this->assertSame('-550.0000', $this->inShop($this->chicken));
        $this->assertSame('-10.0000', $this->inShop($this->onion));
        $this->assertSame(2, StockMovement::where('type', StockMovementType::SaleDeduction)->count());
    }

    public function test_cancelling_returns_exactly_what_was_used_even_if_the_recipe_changed(): void
    {
        $burger = $this->makeMenuItem($this->shop, 'Zinger', [$this->chicken->id => '150']);
        $order = $this->makeOrder($this->shop, [[$burger, 1, []]]);
        $this->inventory->deductForOrder($order);
        $burger->recipes()->first()->update(['quantity_required' => '999']);

        $this->inventory->returnForOrder($order, $this->owner, 'Customer left');
        $this->inventory->returnForOrder($order, $this->owner, 'Pressed twice');

        $this->assertSame('0.0000', $this->inShop($this->chicken));
    }

    public function test_blocking_shops_refuse_online_sales_but_accept_synced_offline_ones(): void
    {
        $this->shop->update(['block_out_of_stock' => true]);
        $burger = $this->makeMenuItem($this->shop, 'Zinger', [$this->chicken->id => '150']);

        $this->inventory->deductForOrder($this->makeOrder($this->shop, [[$burger, 1, []]], ['synced_at' => now()]));
        $this->assertSame('-150.0000', $this->inShop($this->chicken));

        $this->expectException(InsufficientStockException::class);
        $this->inventory->deductForOrder($this->makeOrder($this->shop, [[$burger, 1, []]]));
    }

    public function test_wastage_and_stock_counts(): void
    {
        $this->inventory->adjustTo($this->shop, $this->chicken, '500', 'Opening count', $this->owner);
        $this->inventory->recordWastage($this->shop, $this->chicken, '20.5', 'Dropped', $this->owner);
        $this->assertSame('479.5000', $this->inShop($this->chicken));
        $this->assertNull($this->inventory->adjustTo($this->shop, $this->chicken, '479.5', 'Recount', $this->owner));
    }

    public function test_ledger_rows_cannot_be_edited(): void
    {
        $movement = $this->inventory->adjustTo($this->shop, $this->chicken, '5', 'Count', $this->owner);
        $this->expectException(LogicException::class);
        $movement->update(['quantity_change' => '1']);
    }

    public function test_another_tenants_ingredient_cannot_be_moved(): void
    {
        $foreign = $this->context()->runAs($this->makeTenant('brand-b'), fn () => $this->makeIngredient('Beef'));
        $this->expectException(ModelNotFoundException::class);
        $this->inventory->adjustTo($this->shop, $foreign, '5', 'Count', $this->owner);
    }

    public function test_food_cost_and_allergens_come_from_the_recipe(): void
    {
        $this->chicken->update(['cost_per_unit' => '0.006']);
        $bun = $this->makeIngredient('Bun', Unit::Piece, '0.25');
        $bun->update(['allergens' => ['gluten', 'eggs']]);
        $burger = $this->makeMenuItem($this->shop, 'Zinger', [$this->chicken->id => '150', $bun->id => '1']);

        $this->assertSame(0, bccomp('1.15', $burger->foodCost(), 6));
        $this->assertSame(['eggs', 'gluten'], $burger->allergens());
    }
}
