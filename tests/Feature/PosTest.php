<?php

namespace Tests\Feature;

use App\Enums\AmountType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\Discount;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\ServiceFee;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderPricer;
use App\Services\ShiftService;
use App\Services\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class PosTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const DEVICE = '11111111-1111-4111-8111-111111111111';

    private Tenant $tenant;

    private Shop $shop;

    private User $admin;

    private User $cashier;

    private Till $till;

    private Ingredient $beef;

    private Ingredient $cheese;

    private MenuItem $burger;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantProvisioner::class)->create(
            ['name' => 'Grill House', 'slug' => 'grill-house', 'is_active' => true, 'vat_number' => 'GB123456789'],
            ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password'],
        );
        $this->context()->set($this->tenant);
        $this->shop = $this->makeShop('CAM');
        $this->admin = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        $this->admin->setPin('9001');
        $this->admin->save();
        $this->cashier = $this->makeUser(UserRole::Cashier, $this->shop);
        $this->cashier->setPin('1001');
        $this->cashier->save();
        $this->enter();

        $this->till = Till::create(['name' => 'Front', 'code' => 'T1', 'device_id' => self::DEVICE])->refresh();
        $this->beef = $this->makeIngredient('Beef', cost: '0.01');
        $this->cheese = $this->makeIngredient('Cheese', cost: '0.02');
        $rate = TaxRate::where('rate', '20')->firstOrFail();
        $this->burger = $this->makeMenuItem($this->shop, 'Burger', [$this->beef->id => '100'], ['tax_rate_id' => $rate->id]);
        $inventory = app(InventoryService::class);
        $inventory->adjustTo($this->shop, $this->beef, '1000', 'Count', $this->admin);
        $inventory->adjustTo($this->shop, $this->cheese, '1000', 'Count', $this->admin);
        $this->actingAs($this->cashier, 'web');
    }

    private function enter(): void
    {
        $this->context()->set($this->tenant, $this->shop);
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
    }

    private function url(string $path = ''): string
    {
        return "/grill-house/shops/{$this->shop->id}/pos{$path}";
    }

    private function send(string $method, string $path, array $data = []): TestResponse
    {
        $response = $this->json($method, $this->url($path), $data);
        $this->enter(); // the request ends the tenant context

        return $response;
    }

    private function openShift(int $cash = 10000): Shift
    {
        $id = $this->send('POST', '/shifts', ['till_id' => $this->till->id, 'device_id' => self::DEVICE, 'cashier_id' => $this->cashier->id, 'opening_cash' => $cash])->assertCreated()->json('id');

        return Shift::findOrFail($id);
    }

    /** What the till would send for this basket. */
    private function sale(Shift $shift, array $items, array $extra = []): array
    {
        $bundle = $this->send('GET', '/bundle')->assertOk()->json();
        $cart = $extra + ['order_type' => 'takeaway', 'items' => $items, 'discount_id' => null, 'fee_ids' => []];
        $total = app(OrderPricer::class)->price($bundle['menu'], $cart)['total'];

        return $cart + [
            'uuid' => (string) Str::uuid(), 'device_id' => self::DEVICE, 'shift_id' => $shift->id, 'cashier_id' => $this->cashier->id,
            'order_no' => sprintf('T1-%04d', ++$this->number), 'menu_hash' => $bundle['menu_hash'], 'offline' => false, 'placed_at' => now()->toIso8601String(),
            'total' => $total, 'notes' => null, 'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total + 50]],
        ];
    }

    private function burgers(int $quantity = 1, array $modifiers = []): array
    {
        return ['item_id' => $this->burger->id, 'quantity' => $quantity, 'modifiers' => $modifiers];
    }

    private function stock(Ingredient $ingredient): string
    {
        return ShopStock::where('ingredient_id', $ingredient->id)->value('quantity');
    }

    public function test_a_sale_is_priced_stored_and_deducted_once(): void
    {
        $shift = $this->openShift();
        $sale = $this->sale($shift, [$this->burgers(2)]);
        $this->assertSame(1100, $sale['total']);

        $receipt = $this->send('POST', '/orders', $sale)->assertCreated()->json();
        $this->assertSame([1100, 183, 917, 'T1-0001', 'Takeaway', 'GB123456789'], [$receipt['total'], $receipt['vat'], $receipt['net'], $receipt['order_no'], $receipt['order_type'], $receipt['vat_number']]);
        $this->assertSame(50, $receipt['payments'][0]['change']);
        $this->assertSame('800.0000', $this->stock($this->beef));

        // The connection dropped before the reply arrived, so the till sends it again.
        $this->send('POST', '/orders', ['offline' => true] + $sale)->assertOk();
        $this->assertSame(1, Order::count());
        $this->assertSame('800.0000', $this->stock($this->beef));

        // A receipt never changes, even when the VAT rate does.
        TaxRate::query()->update(['rate' => '5']);
        $this->assertSame(183, $this->send('GET', '/orders')->json('0.vat'));
        $this->assertSame(1, $this->send('GET', '/bundle')->json('tills.0.last_number'));
    }

    public function test_modifiers_meals_discounts_and_fees(): void
    {
        $group = ModifierGroup::create(['name' => 'Extras']);
        $extra = Modifier::create(['modifier_group_id' => $group->id, 'name' => 'Extra cheese', 'price' => '1.00', 'action' => 'add', 'ingredient_id' => $this->cheese->id, 'ingredient_qty' => '20'])->refresh();
        $without = Modifier::create(['modifier_group_id' => $group->id, 'name' => 'No beef', 'price' => '0', 'action' => 'remove', 'ingredient_id' => $this->beef->id])->refresh();
        $this->burger->modifierGroups()->attach($group->id, ['tenant_id' => $this->tenant->id, 'shop_id' => $this->shop->id, 'sort_order' => 0]);
        $zero = TaxRate::where('rate', '0')->firstOrFail();
        $salad = $this->makeMenuItem($this->shop, 'Salad', [$this->cheese->id => '10'], ['price_takeaway' => '2.75', 'tax_rate_id' => $zero->id]);
        $meal = $this->makeMenuItem($this->shop, 'Meal', [], ['type' => 'combo', 'price_takeaway' => '6.00']);
        $slots = [];
        foreach ([$this->burger, $salad] as $item) {
            $slot = ComboSlot::create(['menu_item_id' => $meal->id, 'name' => $item->name, 'quantity' => 1]);
            ComboSlotOption::create(['combo_slot_id' => $slot->id, 'menu_item_id' => $item->id, 'upcharge' => '0']);
            $slots[] = $slot->id;
        }
        $discount = Discount::create(['name' => 'Staff', 'type' => AmountType::Percent, 'value' => '10']);
        ServiceFee::create(['shop_id' => $this->shop->id, 'name' => 'Bag', 'type' => AmountType::Fixed, 'value' => '0.10', 'applies_to' => 'takeaway', 'is_automatic' => true, 'tax_rate_id' => $this->burger->tax_rate_id]);

        $shift = $this->openShift();
        $sale = $this->sale($shift, [
            $this->burgers(1, [$extra->id]),
            ['item_id' => $meal->id, 'quantity' => 2, 'choices' => [
                ['slot_id' => $slots[0], 'item_id' => $this->burger->id, 'modifiers' => [$without->id]],
                ['slot_id' => $slots[1], 'item_id' => $salad->id, 'modifiers' => []],
            ]],
        ], ['discount_id' => $discount->id]);
        // 6.50 + 2 x 6.00 = 18.50, less 10% = 16.65, plus a 0.10 bag.
        $this->assertSame(1675, $sale['total']);
        $receipt = $this->send('POST', '/orders', $sale)->assertCreated()->json();

        $this->assertSame([185, 10, 1675], [$receipt['discount'], $receipt['fees'][0]['amount'], $receipt['total']]);
        // The meal is split 2:1 by normal price: 4.00 burger at 20% and 2.00 salad at 0%, twice, less 10%.
        $this->assertSame([2000 => 1315, 0 => 360], array_column($receipt['vat_lines'], 'gross', 'rate'));
        $this->assertSame(['No beef'], $receipt['lines'][1]['components'][0]['modifiers']);
        $this->assertSame('900.0000', $this->stock($this->beef));
        $this->assertSame('960.0000', $this->stock($this->cheese));

        $this->send('POST', '/orders', $this->sale($shift, [$this->burgers()]) + [])->assertCreated();
        $bad = $this->sale($shift, [$this->burgers()]);
        $bad['items'][0]['modifiers'] = [999999];
        $this->send('POST', '/orders', $bad)->assertStatus(422)->assertJson(['reason' => 'unavailable']);
    }

    public function test_an_online_sale_needs_current_prices_payment_and_stock(): void
    {
        $shift = $this->openShift();
        $sale = $this->sale($shift, [$this->burgers()]);

        $this->send('POST', '/orders', ['payments' => []] + $sale)->assertStatus(422)->assertJson(['reason' => 'payment_required']);
        $this->send('POST', '/orders', ['payments' => [['method' => 'card', 'amount' => 100]]] + $sale)->assertStatus(422)->assertJson(['reason' => 'payment_mismatch']);
        $this->send('POST', '/orders', ['payments' => [['method' => 'cash', 'amount' => 550, 'tendered' => 500]]] + $sale)->assertStatus(422);
        $this->send('POST', '/orders', ['total' => 1] + $sale)->assertStatus(409);
        $this->burger->update(['price_takeaway' => '9.00']);
        $this->send('POST', '/orders', $sale)->assertStatus(409)->assertJson(['reason' => 'menu_changed']);

        $this->shop->update(['block_out_of_stock' => true]);
        $this->enter();
        $this->send('POST', '/orders', $this->sale($shift, [$this->burgers(11)]))->assertStatus(422)->assertJson(['reason' => 'out_of_stock']);
        $this->assertSame(0, Order::count());
        $this->assertSame('1000.0000', $this->stock($this->beef));

        // The food is already gone, so an offline sale is never refused for stock.
        $this->send('POST', '/orders', ['offline' => true] + $this->sale($shift, [$this->burgers(11)]))->assertCreated();
        $this->assertSame('-100.0000', $this->stock($this->beef));
    }

    public function test_offline_sales_keep_the_old_price_and_flag_problems(): void
    {
        $shift = $this->openShift();
        $sale = $this->sale($shift, [$this->burgers()]);
        $late = $this->sale($shift, [$this->burgers()], ['order_type' => 'takeaway']);
        $wrong = $this->sale($shift, [$this->burgers()]);
        $this->burger->update(['price_takeaway' => '9.00']);
        $this->burger->delete();
        $this->travel(30)->minutes();

        $this->send('POST', '/orders', ['offline' => true, 'placed_at' => now()->subMinutes(2)->toIso8601String()] + $sale)->assertCreated();
        $order = Order::where('client_uuid', $sale['uuid'])->firstOrFail();
        $this->assertSame(['5.50', null, OrderStatus::Pending], [$order->total_amount, $order->review_reason, $order->status]);
        $this->assertNotNull($order->synced_at);

        // Sold 25 minutes ago under a number that was used meanwhile.
        $this->send('POST', '/orders', ['offline' => true, 'order_no' => $sale['order_no'], 'placed_at' => now()->subMinutes(25)->toIso8601String()] + $late)->assertCreated();
        $order = Order::where('client_uuid', $late['uuid'])->firstOrFail();
        $this->assertSame([$sale['order_no'].'-2', OrderStatus::Completed], [$order->order_no, $order->status]);

        $this->send('POST', '/orders', ['offline' => true, 'total' => 500, 'device_id' => (string) Str::uuid(), 'payments' => [['method' => 'card', 'amount' => 500]]] + $wrong)->assertCreated();
        $order = Order::where('client_uuid', $wrong['uuid'])->firstOrFail();
        $this->assertStringContainsString('charged £5.00, but the menu gives £5.50', $order->review_reason);
        $this->assertStringContainsString('no longer linked', $order->review_reason);
    }

    public function test_shift_totals_and_a_late_sale_after_closing(): void
    {
        $shift = $this->openShift(10000);
        $this->send('POST', '/shifts', ['till_id' => $this->till->id, 'device_id' => self::DEVICE, 'cashier_id' => $this->cashier->id, 'opening_cash' => 0])->assertStatus(409);
        $late = $this->sale($shift, [$this->burgers()]);
        $this->send('POST', '/orders', $this->sale($shift, [$this->burgers(2)]))->assertCreated();
        $split = $this->sale($shift, [$this->burgers()]);
        $split['payments'] = [['method' => 'cash', 'amount' => 200], ['method' => 'card', 'amount' => 350]];
        $this->send('POST', '/orders', $split)->assertCreated();
        $this->send('POST', "/shifts/{$shift->id}/cash", ['cashier_id' => $this->cashier->id, 'type' => 'out', 'amount' => 1500, 'reason' => 'Milk'])->assertOk();

        $report = $this->send('GET', "/shifts/{$shift->id}")->assertOk()->json();
        $this->assertSame(['X', 2, '16.50', '13.00', '3.50', '98.00'], [$report['type'], $report['orders'], $report['gross'], $report['cash_sales'], $report['card_sales'], $report['expected_cash']]);

        $report = $this->send('POST', "/shifts/{$shift->id}/close", ['cashier_id' => $this->cashier->id, 'actual_cash' => 9750])->assertOk()->json();
        $this->assertSame(['Z', '-0.50'], [$report['type'], $report['difference']]);
        $this->send('POST', '/orders', $this->sale($shift, [$this->burgers()]))->assertStatus(409)->assertJson(['reason' => 'shift_closed']);

        // Sold offline before closing, received after it.
        $this->send('POST', '/orders', ['offline' => true] + $late)->assertCreated();
        $this->assertSame('103.50', $shift->refresh()->expected_cash);
    }

    public function test_refunds_need_a_manager_and_add_up_exactly(): void
    {
        ServiceFee::create(['shop_id' => $this->shop->id, 'name' => 'Bag', 'type' => AmountType::Fixed, 'value' => '0.10', 'applies_to' => 'both', 'is_automatic' => true]);
        $shift = $this->openShift();
        $receipt = $this->send('POST', '/orders', $this->sale($shift, [$this->burgers(3)]))->assertCreated()->json();
        $refund = ['shift_id' => $shift->id, 'cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id, 'pin' => '9001', 'method' => 'cash',
            'reason' => 'Cold', 'prepared' => true, 'items' => [['id' => $receipt['lines'][0]['id'], 'quantity' => 1]]];

        $this->send('POST', "/orders/{$receipt['id']}/refund", ['pin' => '1234'] + $refund)->assertStatus(422)->assertJson(['reason' => 'pin_wrong']);
        $this->send('POST', "/orders/{$receipt['id']}/refund", ['manager_id' => $this->cashier->id, 'pin' => '1001'] + $refund)->assertStatus(422);
        $this->assertSame('700.0000', $this->stock($this->beef));

        // Already made: stock is unchanged, and the food shows up as wastage.
        $this->send('POST', "/orders/{$receipt['id']}/refund", $refund)->assertOk()->assertJson(['payment_status' => 'partially_refunded']);
        $this->assertSame('700.0000', $this->stock($this->beef));
        $this->assertSame('-100.0000', StockMovement::where('type', StockMovementType::Wastage)->value('quantity_change'));

        $rest = ['prepared' => false, 'items' => [['id' => $receipt['lines'][0]['id'], 'quantity' => 2]]] + $refund;
        $this->send('POST', "/orders/{$receipt['id']}/refund", ['items' => [['id' => $receipt['lines'][0]['id'], 'quantity' => 3]]] + $rest)->assertStatus(422);
        $this->send('POST', "/orders/{$receipt['id']}/refund", $rest)->assertOk()->assertJson(['payment_status' => 'refunded', 'status' => 'cancelled']);
        $order = Order::with('refunds')->findOrFail($receipt['id']);
        $this->assertSame([$order->total_amount, $order->vat_amount], [bcadd('0', (string) $order->refunds->sum('amount'), 2), bcadd('0', (string) $order->refunds->sum('vat_amount'), 2)]);
        $this->assertSame('900.0000', $this->stock($this->beef));
        $this->assertSame('100.00', $this->send('GET', "/shifts/{$shift->id}")->json('expected_cash'));
        $this->send('POST', "/orders/{$receipt['id']}/refund", $rest)->assertStatus(409);
    }

    public function test_pay_later_orders_can_be_paid_or_cancelled(): void
    {
        $this->shop->update(['allow_pay_later' => true]);
        $this->enter();
        $shift = $this->openShift();
        $place = fn () => $this->send('POST', '/orders', ['payments' => []] + $this->sale($shift, [$this->burgers()], ['order_type' => 'eat_in']))->assertCreated()->json();

        $first = $place();
        $this->assertSame(['unpaid', '900.0000'], [$first['payment_status'], $this->stock($this->beef)]);
        $pay = ['shift_id' => $shift->id, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'card', 'amount' => 600]]];
        $this->send('POST', "/orders/{$first['id']}/pay", $pay)->assertOk()->assertJson(['payment_status' => 'paid']);
        $this->send('POST', "/orders/{$first['id']}/pay", $pay)->assertStatus(409);

        $second = $place();
        $this->send('POST', "/orders/{$second['id']}/cancel", ['cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id, 'pin' => '9001', 'reason' => 'Left', 'prepared' => false])
            ->assertOk()->assertJson(['status' => 'cancelled']);
        $this->assertSame('900.0000', $this->stock($this->beef));
        $this->assertSame(1, $this->send('GET', "/shifts/{$shift->id}")->json('orders'));
    }

    public function test_tills_pins_and_access_are_protected(): void
    {
        $other = (string) Str::uuid();
        $this->send('POST', '/till', ['till_id' => $this->till->id, 'device_id' => $other])->assertStatus(409);
        $second = Till::create(['name' => 'Back', 'code' => 'T2'])->refresh();
        $this->send('POST', '/till', ['till_id' => $second->id, 'device_id' => self::DEVICE])->assertOk();
        $this->assertNull($this->till->refresh()->device_id);

        $bundle = $this->send('GET', '/bundle')->json();
        $staff = collect($bundle['staff'])->keyBy('id');
        $this->assertNotNull($staff[$this->cashier->id]['pin']);
        $this->assertNull($staff[$this->admin->id]['pin']); // a manager's PIN never leaves the server
        $this->assertStringNotContainsString('9001', json_encode($bundle));

        for ($i = 0; $i < 5; $i++) {
            $this->send('POST', '/pin', ['user_id' => $this->cashier->id, 'pin' => '0000'])->assertStatus(422);
        }
        $this->send('POST', '/pin', ['user_id' => $this->cashier->id, 'pin' => '1001'])->assertStatus(429);
        $this->send('POST', '/pin', ['user_id' => $this->admin->id, 'pin' => '9001'])->assertOk();

        // Another shop's cashier, a kitchen user, another brand and a guest.
        $manchester = $this->makeShop('MAN');
        $this->actingAs($this->makeUser(UserRole::Cashier, $manchester), 'web')->getJson($this->url('/bundle'))->assertForbidden();
        $this->enter();
        $this->actingAs($this->makeUser(UserRole::Kitchen, $this->shop), 'web')->getJson($this->url('/bundle'))->assertForbidden();
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $stranger = $this->context()->runAs($rival, fn () => $this->makeUser(UserRole::SuperAdmin));
        $this->assertContains($this->actingAs($stranger, 'web')->getJson($this->url('/bundle'))->status(), [401, 403]);
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->context()->clear();
        $this->getJson($this->url('/bundle'))->assertUnauthorized();
        $this->get($this->url())->assertRedirect('/grill-house/login');
    }

    public function test_records_of_another_shop_cannot_be_used(): void
    {
        $this->context()->set($this->tenant);
        $manchester = $this->makeShop('MAN');
        $foreign = $this->makeOrder($manchester, []);
        $foreignTill = Till::create(['shop_id' => $manchester->id, 'name' => 'M', 'code' => 'T1', 'device_id' => (string) Str::uuid()]);
        $foreignShift = Shift::create(['shop_id' => $manchester->id, 'till_id' => $foreignTill->id, 'opened_by' => $this->admin->id, 'opened_at' => now(), 'opening_cash' => '0']);
        $this->enter();
        $shift = $this->openShift();

        $this->send('GET', "/shifts/{$foreignShift->id}")->assertNotFound();
        $this->send('POST', "/orders/{$foreign->id}/pay", ['shift_id' => $shift->id, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'card', 'amount' => 600]]])->assertNotFound();
        $this->send('POST', '/orders', ['shift_id' => $foreignShift->id] + $this->sale($shift, [$this->burgers()]))->assertNotFound();
        $this->send('POST', '/orders', ['cashier_id' => $this->makeUser(UserRole::Cashier, $manchester)->id] + $this->sale($shift, [$this->burgers()]))->assertForbidden();
    }

    public function test_the_kitchen_moves_orders_and_every_page_renders(): void
    {
        $shift = $this->openShift();
        $sale = ['notes' => 'Allergy: nuts'] + $this->sale($shift, [['notes' => 'Well done'] + $this->burgers()]);
        $id = $this->send('POST', '/orders', $sale)->json('id');
        $this->send('POST', '/orders', ['offline' => true] + $this->sale($shift, [$this->burgers()]))->assertCreated();
        Order::latest('id')->first()->update(['review_reason' => 'Check this one']);
        $this->get($this->url())->assertOk()->assertSee('x-data="pos(', false);

        $this->enter();
        $this->actingAs($this->makeUser(UserRole::Kitchen, $this->shop), 'web')->get("/grill-house/shops/{$this->shop->id}/kitchen")->assertOk()->assertSee('T1-0001');
        $this->enter();
        $kitchen = Volt::test('shop.kitchen')->assertSee('Allergy: nuts')->assertSee('Well done')->assertSee('Paper ticket');
        $kitchen->call('move', $id, 'pending', 1)->call('move', $id, 'pending', 1); // a second screen, tapping late
        $this->assertSame(OrderStatus::Preparing, Order::find($id)->status);
        $kitchen->call('move', $id, 'preparing', 1)->call('move', $id, 'ready', 1);
        $this->assertNotNull(Order::find($id)->completed_at);
        $kitchen->call('move', $id, 'completed', -1);
        $this->assertSame([OrderStatus::Ready, null], [Order::find($id)->status, Order::find($id)->completed_at]);

        $this->actingAs($this->admin, 'web');
        foreach (['orders', 'orders?review=1', 'orders?payment=paid&date=2026-01-01', 'shifts', 'dashboard', 'settings'] as $page) {
            $this->get("/grill-house/shops/{$this->shop->id}/{$page}")->assertOk();
            $this->enter();
        }
        $order = Order::whereNotNull('review_reason')->first();
        Volt::test('shop.orders')->set('review', true)->assertSee('Check this one')->assertDontSee('T1-0001')->call('markReviewed', $order->id);
        $this->assertNull($order->refresh()->review_reason);
        $this->assertSame('X', Volt::test('shop.shifts')->instance()->report($shift->id, app(ShiftService::class))['type']);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
    }
}
