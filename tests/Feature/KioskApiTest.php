<?php

namespace Tests\Feature;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ComboSlot;
use App\Models\Device;
use App\Models\KioskOrder;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StockMovement;
use App\Payments\Kiosk\SimulatedReader;
use App\Services\KitchenService;
use App\Services\MenuCopier;
use App\Services\ReportService;
use App\Services\ShiftService;
use App\Support\ShopPulse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsKiosk;
use Tests\TestCase;

/** /api/v1/kiosk, as the kiosk app uses it, and what the till, the kitchen and the website make of its orders. */
class KioskApiTest extends TestCase
{
    use BuildsKiosk, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildKiosk();
    }

    public function test_a_manager_sets_a_kiosk_up_and_its_token_opens_nothing_else(): void
    {
        $this->api('POST', '/login', ['app' => 'kiosk', 'brand' => 'grill-house', 'email' => $this->cashier->email, 'password' => 'password', 'device_id' => (string) Str::uuid(), 'device_name' => 'X'], null)
            ->assertForbidden()->assertJsonPath('reason', 'no_access');
        foreach (['/pos/bundle', '/kitchen/orders', '/tv/menu'] as $other) {
            $this->api('GET', $other)->assertForbidden()->assertJsonPath('reason', 'wrong_app');
        }
        $this->api('GET', '/kiosk/bundle', [], null)->assertUnauthorized();
        $second = $this->linkKiosk((string) Str::uuid());
        $this->api('GET', '/kiosk/bundle', [], $second)->assertOk();
        $this->api('GET', '/kiosk/bundle')->assertOk();
    }

    public function test_the_bundle_has_the_brand_and_the_menu_with_both_prices(): void
    {
        $fries = $this->fries(['price_online' => '9.99', 'is_online' => false, 'liked_rank' => 1]);
        $hidden = $this->makeMenuItem($this->shop, 'Beer', [], ['is_on_kiosk' => false]);
        $answer = $this->api('GET', '/kiosk/bundle')->assertOk()->assertJsonPath('closed', null)->assertJsonPath('brand.name', $this->tenant->name)->assertJsonPath('shop.name', $this->shop->name)
            ->assertJsonPath('colours.brand', '#ffd400')->assertJsonPath('pay', ['card' => 'simulated', 'minutes' => 30])->assertJsonPath('managers', [['id' => $this->admin->id, 'name' => $this->admin->name]]);
        $this->assertNotEmpty($answer->json('banners'));
        $this->assertCount(14, $answer->json('allergens'));
        $items = collect($answer->json('menu.items'))->keyBy('id');
        $this->assertSame([600, 550], [$items[$this->burger->id]['eat_in'], $items[$this->burger->id]['takeaway']]);
        $this->assertSame([300, 280], [$items[$fries->id]['eat_in'], $items[$fries->id]['takeaway']], 'The till\'s price, not the online one');
        $this->assertFalse($items->has($hidden->id));
        $this->assertSame('liked', $answer->json('menu.highlights.0.id'));
        $this->assertStringNotContainsString('pin', implode(',', array_keys($answer->json('managers.0'))));

        $this->api('GET', '/kiosk/bundle?hash='.$answer->json('menu_hash'))->assertOk()->assertJsonPath('menu', null);
        $this->burger->update(['price_eat_in' => '6.50']);
        $this->api('GET', '/kiosk/bundle?hash='.$answer->json('menu_hash'))->assertJsonPath('menu.items.0.eat_in', 650);
    }

    public function test_prices_with_vat_on_top_are_shown_with_vat(): void
    {
        $this->shop->update(['prices_include_vat' => false]);
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('menu.items.0.eat_in', 720)->assertJsonPath('menu.items.0.takeaway', 660);
        $this->api('POST', '/kiosk/price', $this->meal())->assertOk()->assertJsonPath('total', 1440)->assertJsonPath('vat', 240);
    }

    public function test_a_hidden_dish_can_only_be_had_in_a_meal(): void
    {
        $fries = $this->fries(['is_on_kiosk' => false]);
        $meal = $this->makeMenuItem($this->shop, 'Burger meal', [], ['type' => 'combo', 'price_eat_in' => '8.00', 'price_takeaway' => '7.50']);
        $choices = [];
        foreach ([$this->burger, $fries] as $i => $dish) {
            $slot = ComboSlot::create(['shop_id' => $this->shop->id, 'menu_item_id' => $meal->id, 'name' => "Part {$i}", 'quantity' => 1, 'sort_order' => $i]);
            $slot->options()->create(['shop_id' => $this->shop->id, 'menu_item_id' => $dish->id, 'upcharge' => '0', 'is_default' => true]);
            $choices[] = ['slot_id' => $slot->id, 'item_id' => $dish->id, 'modifiers' => []];
        }
        $this->beef->update(['allergens' => ['milk']]);
        $this->api('POST', '/kiosk/price', $this->meal(['items' => [['item_id' => $fries->id, 'quantity' => 1]]]))->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $this->api('POST', '/kiosk/price', $this->meal(['items' => [['item_id' => $meal->id, 'quantity' => 1, 'choices' => $choices]]]))->assertOk()
            ->assertJsonPath('total', 800)->assertJsonPath('lines.0.allergens', ['Milk']);
        $items = collect($this->api('GET', '/kiosk/bundle')->json('menu.items'))->keyBy('id');
        $this->assertTrue($items[$fries->id]['only_in_meals']);
        $this->assertNull($items[$meal->id]['allergens'], 'An unknown list must never look like "none"');
    }

    public function test_an_order_for_the_counter_waits_for_the_till_and_then_goes_to_the_kitchen(): void
    {
        $kiosk = $this->ordered();
        $order = $kiosk->order;
        $this->assertSame(['K-0001', OrderStatus::Waiting, PaymentStatus::Unpaid, OrderSource::Kiosk, '12.00', null, 'Eat-In'],
            [$order->order_no, $order->status, $order->payment_status, $order->order_source, $order->total_amount, $order->shift_id, $order->typeLabel()]);
        $this->assertCount(0, app(KitchenService::class)->orders());
        $this->assertSame('1000.0000', $this->stock());
        $today = now(tenant_timezone())->toDateString();
        $this->assertSame(0, app(ReportService::class)->sales($today, $today)['orders'], 'Not a sale before it is paid');

        $row = $this->withTill('GET', '/pos/orders')->assertOk()->assertJsonCount(1)->json(0);
        $this->assertSame(['K-0001', 'unpaid', 'waiting', 1200], [$row['order_no'], $row['payment_status'], $row['status'], $row['total']]);
        $this->travel(10)->minutes();
        $this->withTill('POST', "/pos/orders/{$order->id}/pay", ['shift_id' => $this->shift->id, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'cash', 'amount' => 1200, 'tendered' => 2000]]])
            ->assertOk()->assertJsonPath('payment_status', 'paid')->assertJsonPath('status', 'pending')->assertJsonPath('cashier', $this->cashier->name);

        $order->refresh();
        $this->assertSame([OrderStatus::Pending, $this->shift->id], [$order->status, $order->shift_id]);
        $this->assertTrue($order->placed_at->eq(now()), 'The kitchen\'s clock starts at the payment');
        $this->assertSame(KioskOrder::DONE, $kiosk->refresh()->state);
        $this->assertCount(1, app(KitchenService::class)->orders());
        $this->assertSame('800.0000', $this->stock());
        $report = app(ShiftService::class)->report($this->shift->refresh());
        $this->assertSame(['12.00', '62.00', 1], [$report['cash_sales'], $report['expected_cash'], $report['orders']]);

        // Half an hour later it is safe.
        $this->travel(60)->minutes();
        $this->artisan('kiosk:tend')->assertSuccessful();
        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
    }

    public function test_an_order_nobody_pays_disappears_after_half_an_hour(): void
    {
        $kiosk = $this->ordered();
        $this->travel(29)->minutes();
        $this->artisan('kiosk:tend');
        $this->assertSame(OrderStatus::Waiting, $kiosk->order->refresh()->status);
        $this->travel(2)->minutes();
        $this->context()->clear(); // as the scheduler runs it
        $this->artisan('kiosk:tend')->assertSuccessful();
        $this->context()->set($this->tenant, $this->shop);
        $order = $kiosk->order->refresh();
        $this->assertSame([OrderStatus::Cancelled, 'Not paid at the counter', KioskOrder::CLOSED], [$order->status, $order->cancel_reason, $kiosk->refresh()->state]);
        $this->assertCount(0, app(KitchenService::class)->cancelled(), 'The kitchen never saw it');
        $this->assertSame(0, StockMovement::where('reference_id', $order->id)->count());
        $this->withTill('POST', "/pos/orders/{$order->id}/pay", ['shift_id' => $this->shift->id, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'card', 'amount' => 1200]]])->assertConflict();
        $this->api('GET', "/kiosk/orders/{$kiosk->client_uuid}")->assertOk()->assertJsonPath('state', 'closed');
    }

    public function test_staff_can_cancel_a_waiting_order(): void
    {
        $kiosk = $this->ordered();
        $this->withTill('POST', "/pos/orders/{$kiosk->order_id}/cancel", ['cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id, 'pin' => '2468', 'reason' => 'Changed their mind', 'prepared' => false])->assertOk();
        $this->assertSame([OrderStatus::Cancelled, KioskOrder::CLOSED], [$kiosk->order->refresh()->status, $kiosk->refresh()->state]);
        $this->assertCount(0, app(KitchenService::class)->cancelled());
    }

    public function test_a_card_payment_goes_straight_to_the_kitchen_and_belongs_to_no_shift(): void
    {
        $kiosk = $this->ordered(['payment' => 'card']);
        $this->assertSame([KioskOrder::PAYING, null], [$kiosk->state, $kiosk->order_id]);
        $this->assertSame(0, Order::count());
        $path = "/kiosk/orders/{$kiosk->client_uuid}";
        $this->api('GET', $path)->assertOk()->assertJsonPath('state', 'paying')->assertJsonPath('order_no', null);
        $this->api('POST', "{$path}/test-payment", ['approve' => true])->assertOk()->assertJsonPath('state', 'done')->assertJsonPath('order_no', 'K-0001')
            ->assertJsonPath('receipt.payments.0.method', 'kiosk')->assertJsonPath('receipt.payment_status', 'paid');
        $this->api('GET', $path)->assertJsonPath('state', 'done');
        $order = Order::sole();
        $this->assertSame([OrderStatus::Pending, PaymentStatus::Paid, null], [$order->status, $order->payment_status, $order->shift_id]);
        $this->assertSame([PaymentMethod::Kiosk, '12.00', null], [Payment::sole()->method, Payment::sole()->amount, Payment::sole()->shift_id]);
        $this->assertCount(1, app(KitchenService::class)->orders());
        $this->assertSame('800.0000', $this->stock());

        $report = app(ShiftService::class)->report($this->shift->refresh());
        $this->assertSame([0, '0.00', '50.00'], [$report['orders'], $report['card_sales'], $report['expected_cash']]);
        $today = now(tenant_timezone())->toDateString();
        $reports = app(ReportService::class);
        $this->assertSame(['kiosk'], $reports->payments($today, $today)->pluck('method')->all());
        $this->assertSame([['Kiosk', 1]], $reports->bySource($today, $today)->map(fn ($row) => [$row->name, (int) $row->orders])->all());
    }

    public function test_a_refused_or_stopped_card_leaves_nothing_behind(): void
    {
        $refused = $this->ordered(['payment' => 'card']);
        $this->api('POST', "/kiosk/orders/{$refused->client_uuid}/test-payment", ['approve' => false])->assertOk()->assertJsonPath('state', 'closed')->assertJsonPath('declined', true);
        $stopped = $this->ordered(['payment' => 'card']);
        $this->api('POST', "/kiosk/orders/{$stopped->client_uuid}/cancel")->assertOk()->assertJsonPath('state', 'closed')->assertJsonPath('declined', false);
        $this->api('POST', "/kiosk/orders/{$stopped->client_uuid}/test-payment", ['approve' => true])->assertJsonPath('state', 'closed');
        $this->assertSame(0, Order::count());

        // The card was faster than the button.
        $fast = $this->ordered(['payment' => 'card']);
        app(SimulatedReader::class)->answer($fast->payment_ref, true);
        $this->api('POST', "/kiosk/orders/{$fast->client_uuid}/cancel")->assertOk()->assertJsonPath('state', 'done');
        $this->assertSame(1, Order::count());
    }

    public function test_a_payment_the_kiosk_lost_sight_of_is_finished_by_the_server(): void
    {
        $paid = $this->ordered(['payment' => 'card']);
        $left = $this->ordered(['payment' => 'card']);
        app(SimulatedReader::class)->answer($paid->payment_ref, true);
        $this->travel(4)->minutes();
        $this->context()->clear();
        $this->artisan('kiosk:tend')->assertSuccessful();
        $this->context()->set($this->tenant, $this->shop);
        $this->assertSame([KioskOrder::DONE, KioskOrder::CLOSED], [$paid->refresh()->state, $left->refresh()->state]);
        $this->assertSame('cancelled', app(SimulatedReader::class)->read($left->payment_ref)['state']);
        $this->assertSame(1, Order::count());
    }

    public function test_a_charged_card_is_a_sale_even_when_the_last_burger_went_meanwhile(): void
    {
        $this->shop->update(['block_out_of_stock' => true]);
        $kiosk = $this->ordered(['payment' => 'card']);
        $this->shop->stocks()->update(['quantity' => '50']);
        $this->api('POST', "/kiosk/orders/{$kiosk->client_uuid}/test-payment", ['approve' => true])->assertJsonPath('state', 'done');
        $this->assertSame('-150.0000', $this->stock());
    }

    public function test_sold_out_dishes_are_marked_refused_and_cannot_be_paid_at_the_till(): void
    {
        $this->shop->update(['block_out_of_stock' => true]);
        $kiosk = $this->ordered();
        $this->shop->stocks()->update(['quantity' => '50']);
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('menu.items.0.sold_out', true)->assertJsonPath('check', 60);
        $this->api('POST', '/kiosk/orders', $this->meal())->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $this->withTill('POST', "/pos/orders/{$kiosk->order_id}/pay", ['shift_id' => $this->shift->id, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'card', 'amount' => 1200]]])
            ->assertUnprocessable()->assertJsonPath('reason', 'out_of_stock');
        $this->assertSame([OrderStatus::Waiting, 0], [$kiosk->order->refresh()->status, Payment::count()]);
    }

    public function test_the_same_order_is_stored_once_and_a_wrong_total_never(): void
    {
        $meal = $this->meal();
        $first = $this->api('POST', '/kiosk/orders', $meal)->assertCreated()->json();
        $this->api('POST', '/kiosk/orders', $meal)->assertOk()->assertJsonPath('order_no', $first['order_no']);
        $this->assertSame(1, Order::count());
        $this->api('POST', '/kiosk/orders', ['order_type' => 'takeaway', 'total' => 1100] + $meal)->assertConflict()->assertJsonPath('reason', 'already_sent');
        $this->api('POST', '/kiosk/orders', $this->meal(['total' => 1199]))->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $this->api('POST', '/kiosk/orders', $this->meal(['order_type' => 'takeaway', 'total' => 1100]))->assertCreated()->assertJsonPath('order_no', 'K-0002')->assertJsonPath('receipt.order_type', 'Takeaway');
        $this->api('POST', '/kiosk/orders', $this->meal(['items' => []]))->assertUnprocessable();
    }

    public function test_it_is_open_while_a_till_is_and_can_be_paused(): void
    {
        $pulse = fn () => Storage::disk('public')->get(Str::after(ShopPulse::menuUrl($this->shop->id), '/storage/'));
        $before = $pulse();
        app(ShiftService::class)->close($this->shift, $this->cashier, '50.00', null);
        $this->assertNotSame($before, $before = $pulse());
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('closed', 'no_shift');
        $this->api('POST', '/kiosk/orders', $this->meal())->assertConflict()->assertJsonPath('reason', 'closed');
        app(ShiftService::class)->open($this->shift->till, $this->cashier, '50.00');
        $this->assertNotSame($before, $before = $pulse());
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('closed', null);

        $this->api('POST', '/kiosk/staff', ['user_id' => $this->cashier->id, 'pin' => '1357'])->assertUnprocessable()->assertJsonPath('reason', 'pin_wrong');
        $this->api('POST', '/kiosk/staff', ['user_id' => $this->admin->id, 'pin' => '0000'])->assertUnprocessable();
        $this->api('POST', '/kiosk/staff', ['user_id' => $this->admin->id, 'pin' => '2468'])->assertOk()->assertJsonPath('paused', false);
        $this->api('POST', '/kiosk/pause', ['user_id' => $this->admin->id, 'pin' => '9999', 'paused' => true])->assertUnprocessable();
        $this->api('POST', '/kiosk/pause', ['user_id' => $this->admin->id, 'pin' => '2468', 'paused' => true])->assertOk();
        $this->assertNotSame($before, $pulse());
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('closed', 'paused');
        $this->api('POST', '/kiosk/orders', $this->meal())->assertConflict();
        $this->api('POST', '/kiosk/pause', ['user_id' => $this->admin->id, 'pin' => '2468', 'paused' => false])->assertOk();
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('closed', null);
    }

    public function test_real_brands_have_no_pretend_card_reader(): void
    {
        $paid = $this->paidByCard();
        app()->detectEnvironment(fn () => 'production');
        $this->api('GET', '/kiosk/bundle')->assertOk()->assertJsonPath('pay.card', null);
        $this->api('POST', '/kiosk/orders', $this->meal(['payment' => 'card']))->assertUnprocessable()->assertJsonPath('reason', 'payment_method');
        $this->api('POST', "/kiosk/orders/{$paid->client_uuid}/test-payment", ['approve' => true])->assertNotFound();
        $this->api('POST', '/kiosk/orders', $this->meal())->assertCreated();
    }

    public function test_a_kiosk_card_is_refunded_to_the_card_whatever_the_till_says(): void
    {
        $kiosk = $this->paidByCard();
        $line = $kiosk->order->items()->sole();
        $refund = fn (int $quantity) => $this->withTill('POST', "/pos/orders/{$kiosk->order_id}/refund", ['shift_id' => $this->shift->id, 'cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id,
            'pin' => '2468', 'items' => [['id' => $line->id, 'quantity' => $quantity]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true]);
        $refund(1)->assertOk()->assertJsonPath('refunds.0.method', 'kiosk')->assertJsonPath('refunds.0.amount', 600);
        $refund(1)->assertOk()->assertJsonPath('payment_status', 'refunded');
        $this->assertSame([600, 600], array_values(app(SimulatedReader::class)->read($kiosk->payment_ref)['refunds']));
        $report = app(ShiftService::class)->report($this->shift->refresh());
        $this->assertSame(['12.00', '0.00', '50.00'], [$report['kiosk_refunds'], $report['cash_refunds'], $report['expected_cash']]);

        // Nothing is written down when the card company says no.
        $other = $this->paidByCard();
        Cache::forget("simulated-reader:{$other->payment_ref}");
        $this->withTill('POST', "/pos/orders/{$other->order_id}/refund", ['shift_id' => $this->shift->id, 'cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id,
            'pin' => '2468', 'items' => [['id' => $other->order->items()->sole()->id, 'quantity' => 2]], 'method' => 'card', 'reason' => 'Cold', 'prepared' => true])->assertStatus(502);
        $this->assertSame(2, Refund::count());
    }

    public function test_a_kiosk_sees_only_its_own_shop_and_its_own_orders(): void
    {
        $mine = $this->ordered();
        $second = $this->linkKiosk((string) Str::uuid());
        $this->api('GET', "/kiosk/orders/{$mine->client_uuid}", [], $second)->assertNotFound();
        $this->api('POST', "/kiosk/orders/{$mine->client_uuid}/cancel", [], $second)->assertNotFound();

        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        [$dish, $manager] = $this->context()->runAs($rival, function () {
            $shop = $this->makeShop('RIV');

            $manager = $this->makeUser(UserRole::ShopAdmin, $shop);
            $manager->setPin('1111');
            $manager->save();

            return [$this->makeMenuItem($shop, 'Rival burger'), $manager];
        });
        $this->api('POST', '/kiosk/price', $this->meal(['items' => [['item_id' => $dish->id, 'quantity' => 1]]]))->assertConflict();
        $this->api('POST', '/kiosk/staff', ['user_id' => $manager->id, 'pin' => '1111'])->assertUnprocessable();
        $this->assertStringNotContainsString('Rival', $this->api('GET', '/kiosk/bundle')->getContent());
        $this->assertSame(0, $this->context()->runAs($rival, fn () => KioskOrder::count() + Order::count()));
    }

    public function test_the_website_lists_pauses_and_disconnects_kiosks(): void
    {
        $this->actingAs($this->admin, 'web');
        $device = Device::where('app', 'kiosk')->sole();
        $page = Volt::test('shop.settings')->assertSee('Kiosk 1')->call('pauseKiosk', $device->id, true);
        $this->assertNotNull($device->refresh()->paused_at);
        $page->assertSee('Paused')->call('pauseKiosk', $device->id, false);
        $this->assertNull($device->refresh()->paused_at);
        $this->assertThrows(fn () => $page->call('disconnect', $device->id), ModelNotFoundException::class); // that is for kitchen screens
    }

    public function test_a_disconnected_kiosk_stops(): void
    {
        $this->actingAs($this->admin, 'web');
        Volt::test('shop.settings')->call('disconnectKiosk', Device::where('app', 'kiosk')->sole()->id)->assertDontSee('Kiosk 1');
        $this->api('GET', '/kiosk/bundle')->assertUnauthorized()->assertJsonPath('reason', 'signed_out');
    }

    public function test_the_website_shows_where_an_order_came_from(): void
    {
        $this->ordered();
        $this->paidByCard();
        $this->makeOrder($this->shop, [], ['order_no' => 'T1-0009']);
        $this->actingAs($this->admin, 'web');
        Volt::test('shop.orders')->assertSee(['K-0001', 'K-0002', 'T1-0009', 'To pay at the counter'])->set('source', 'kiosk')->assertSee(['K-0001', 'K-0002'])->assertDontSee('T1-0009')
            ->set('source', 'pos')->assertSee('T1-0009')->assertDontSee('K-0001');
        $this->context()->set($this->tenant);
        $this->actingAs($this->makeUser(UserRole::SuperAdmin), 'web');
        Volt::test('tenant.reports')->assertSee(['Where people ordered', 'Card at a kiosk']);
    }

    public function test_the_switch_on_a_dish_is_saved_and_copied(): void
    {
        $this->actingAs($this->admin, 'web');
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        Volt::test('shop.menu-item', ['item' => (string) $this->burger->id])->assertSet('form.is_on_kiosk', true)->set('form.is_on_kiosk', false)->call('save')->assertHasNoErrors();
        $this->assertFalse($this->burger->refresh()->is_on_kiosk);
        $this->context()->set($this->tenant);
        $copy = $this->makeShop('NEW');
        app(MenuCopier::class)->copy($this->shop, $copy);
        $this->assertFalse(MenuItem::where('shop_id', $copy->id)->sole()->is_on_kiosk);
    }

    private function withTill(string $method, string $path, array $data = []): TestResponse
    {
        static $tokens = [];
        $key = spl_object_id($this);
        if (! isset($tokens[$key])) {
            [, $tokens[$key]] = Device::signIn($this->admin, 'pos', $this->tillId, 'Till tablet');
            Device::where('app', 'pos')->update(['shop_id' => $this->shop->id]);
        }

        return $this->api($method, $path, $data, $tokens[$key]);
    }
}
