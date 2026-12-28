<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Device;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\Till;
use App\Services\RefundService;
use App\Support\TrackedOrder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** /api/v1/kitchen, as the kitchen screen app uses it. */
class KitchenApiTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const DEVICE = '44444444-4444-4444-8444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
    }

    /** A request from an app: no session, no cookies, only a token. */
    private function api(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null]);
        $response = $this->json($method, "/api/v1{$path}", $data, $token === null ? [] : ['Authorization' => "Bearer {$token}", 'X-App-Version' => '1.0.0']);
        $this->context()->set($this->tenant, $this->shop);

        return $response;
    }

    private function login(array $changes = []): TestResponse
    {
        return $this->api('POST', '/login', $changes + ['app' => 'kitchen', 'brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => self::DEVICE, 'device_name' => 'Grill tablet']);
    }

    private function linked(string $device = self::DEVICE): string
    {
        $token = $this->login(['device_id' => $device])->assertCreated()->json('token');
        $this->api('POST', '/kitchen/link', ['shop_id' => $this->shop->id], $token)->assertOk();

        return $token;
    }

    private function newOrder(array $changes = [], int $quantity = 2): Order
    {
        return $this->makeOrder($this->shop, [[$this->burger, $quantity, [['name' => 'No onion', 'action' => 'remove'], ['name' => 'Cheese', 'action' => 'add']]]], $changes);
    }

    public function test_a_manager_links_a_screen_to_a_shop_only(): void
    {
        $this->login(['email' => $this->makeUser(UserRole::Kitchen, $this->shop)->email])->assertForbidden()->assertJsonPath('reason', 'no_access');
        $this->context()->set($this->tenant);
        $other = $this->makeShop('MAN');
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $rivalShop = $this->context()->runAs($rival, fn () => $this->makeShop('RIV'));
        $this->context()->setShop($this->shop);

        $token = $this->login()->assertCreated()->json('token');
        $this->api('GET', '/kitchen/orders', [], $token)->assertConflict()->assertJsonPath('reason', 'not_set_up');
        $this->api('GET', '/kitchen/shops', [], $token)->assertOk()->assertExactJson([['id' => $this->shop->id, 'name' => $this->shop->name]]);
        $this->api('POST', '/kitchen/link', [], $token)->assertUnprocessable();
        $this->api('POST', '/kitchen/link', ['shop_id' => $other->id], $token)->assertForbidden();
        $this->api('POST', '/kitchen/link', ['shop_id' => $rivalShop->id], $token)->assertNotFound();
        $this->assertNull(Device::sole()->shop_id);
        $this->api('POST', '/kitchen/link', ['shop_id' => $this->shop->id], $token)->assertOk();
        $this->api('POST', '/kitchen/link', ['shop_id' => $this->shop->id], $token)->assertConflict()->assertJsonPath('reason', 'already_linked');
        $this->api('GET', '/kitchen/orders', [], $token)->assertOk()->assertJsonPath('shop.name', $this->shop->name)->assertJsonPath('brand.slug', 'grill-house')
            ->assertJsonPath('prep_minutes', $this->shop->prep_minutes)->assertJsonCount(0, 'orders');

        // Several screens can work in one shop.
        $second = $this->linked((string) Str::uuid());
        $this->api('GET', '/kitchen/orders', [], $token)->assertOk();
        $this->api('GET', '/kitchen/orders', [], $second)->assertOk();
    }

    public function test_an_order_shows_what_the_kitchen_needs(): void
    {
        $token = $this->linked();
        $order = $this->newOrder(['order_no' => 'T1-0001', 'kitchen_notes' => 'Allergy: nuts', 'synced_at' => now(), 'payment_status' => 'unpaid', 'order_type' => 'eat_in']);
        $meal = $order->items()->first();
        $meal->update(['notes' => 'Well done', 'allergens_json' => ['Milk']]);
        $order->items()->create(['shop_id' => $this->shop->id, 'parent_id' => $meal->id, 'menu_item_id' => $this->burger->id, 'item_name' => 'Fries', 'quantity' => 4,
            'unit_price' => '0', 'tax_rate' => '20', 'net_amount' => '0', 'vat_amount' => '0', 'line_total' => '0']);

        $answer = $this->api('GET', '/kitchen/orders', [], $token)->assertOk()->assertJsonCount(1, 'orders');
        $row = $answer->json('orders.0');
        $this->assertSame([$order->id, 'T1-0001', 'pending', 'Eat-In', true, true, 'Allergy: nuts', null],
            [$row['id'], $row['order_no'], $row['status'], $row['type'], $row['unpaid'], $row['paper_ticket'], $row['notes'], $row['online']]);
        $this->assertCount(1, $row['items']);
        $this->assertSame(['Burger', 2, 'Well done', ['Milk'], 0], [$row['items'][0]['name'], $row['items'][0]['quantity'], $row['items'][0]['notes'], $row['items'][0]['allergens'], $row['items'][0]['refunded']]);
        $this->assertSame([['name' => 'No onion', 'remove' => true], ['name' => 'Cheese', 'remove' => false]], $row['items'][0]['modifiers']);
        $this->assertSame([['Fries', 2]], array_map(fn ($part) => [$part['name'], $part['quantity']], $row['items'][0]['parts']));
        foreach (['price', 'total', 'phone', 'address', 'email'] as $private) {
            $this->assertStringNotContainsString($private, $answer->getContent());
        }
    }

    public function test_orders_move_through_the_steps_and_back(): void
    {
        $token = $this->linked();
        $id = $this->newOrder()->id;
        $move = fn (string $from, int $by) => $this->api('POST', "/kitchen/orders/{$id}/move", ['from' => $from, 'by' => $by], $token);
        $move('pending', -1)->assertOk()->assertJsonPath('status', 'pending');
        $move('pending', 1)->assertOk()->assertJsonPath('status', 'preparing');
        $move('preparing', 1)->assertJsonPath('status', 'ready');
        $move('ready', 1)->assertJsonPath('status', 'completed');
        $this->assertNotNull(Order::find($id)->completed_at);
        $this->api('GET', '/kitchen/orders', [], $token)->assertJsonPath('orders.0.status', 'completed');
        $move('completed', 1)->assertOk()->assertJsonPath('status', 'completed');
        $move('completed', -1)->assertJsonPath('status', 'ready')->assertJsonPath('completed_at', null);
        foreach ([['from' => 'cancelled', 'by' => 1], ['from' => 'pending', 'by' => 2], ['from' => 'pending'], []] as $wrong) {
            $this->api('POST', "/kitchen/orders/{$id}/move", $wrong, $token)->assertUnprocessable();
        }

        // Finished an hour ago is history.
        $move('ready', 1);
        $this->travel(61)->minutes();
        $this->api('GET', '/kitchen/orders', [], $token)->assertJsonCount(0, 'orders');
    }

    public function test_two_screens_move_an_order_only_one_step(): void
    {
        [$first, $second] = [$this->linked(), $this->linked((string) Str::uuid())];
        $id = $this->newOrder()->id;
        foreach ([$first, $second, $first] as $token) {
            $this->api('POST', "/kitchen/orders/{$id}/move", ['from' => 'pending', 'by' => 1], $token)->assertOk()->assertJsonPath('status', 'preparing');
        }

        // The website's screen follows the same rule.
        $this->actingAs($this->admin, 'web');
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        $web = Volt::test('shop.kitchen');
        $this->api('POST', "/kitchen/orders/{$id}/move", ['from' => 'preparing', 'by' => 1], $first)->assertJsonPath('status', 'ready');
        $web->call('move', $id, 'preparing', 1);
        $this->assertSame(OrderStatus::Ready, Order::find($id)->status);
        $web->call('move', $id, 'ready', 1);
        $this->api('POST', "/kitchen/orders/{$id}/move", ['from' => 'ready', 'by' => 1], $second)->assertJsonPath('status', 'completed');
    }

    public function test_a_cancelled_order_stays_until_someone_presses_ok(): void
    {
        [$first, $second] = [$this->linked(), $this->linked((string) Str::uuid())];
        $order = $this->newOrder(['payment_status' => 'unpaid']);
        $this->api('POST', "/kitchen/orders/{$order->id}/seen", [], $first)->assertOk();
        app(RefundService::class)->cancel($order, 'Customer left', false, $this->admin);
        foreach ([$first, $second] as $token) {
            $this->api('GET', '/kitchen/orders', [], $token)->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.status', 'cancelled')->assertJsonPath('orders.0.cancel_reason', 'Customer left');
        }
        $this->api('POST', "/kitchen/orders/{$order->id}/move", ['from' => 'pending', 'by' => 1], $first)->assertOk()->assertJsonPath('status', 'cancelled');
        // The website's screen still simply leaves it out.
        $this->actingAs($this->admin, 'web');
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        Volt::test('shop.kitchen')->assertDontSee($order->order_no);

        $this->api('POST', "/kitchen/orders/{$order->id}/seen", [], $first)->assertOk();
        $this->api('GET', '/kitchen/orders', [], $second)->assertJsonCount(0, 'orders');

        $old = $this->newOrder(['payment_status' => 'unpaid']);
        app(RefundService::class)->cancel($old, 'Customer left', false, $this->admin);
        $this->travel(13)->hours();
        $this->api('GET', '/kitchen/orders', [], $first)->assertJsonCount(0, 'orders');
    }

    public function test_refunded_dishes_are_marked(): void
    {
        $token = $this->linked();
        $order = $this->newOrder(['payment_status' => PaymentStatus::PartiallyRefunded], 3);
        $till = Till::create(['name' => 'Front', 'code' => 'T1']);
        $shift = Shift::create(['till_id' => $till->id, 'opened_by' => $this->admin->id, 'opened_at' => now(), 'opening_cash' => '0']);
        Refund::create(['order_id' => $order->id, 'shift_id' => $shift->id, 'method' => 'cash', 'amount' => '2.00', 'vat_amount' => '0.33', 'reason' => 'Changed their mind', 'returned_to_stock' => true,
            'items_json' => [['order_item_id' => $order->items()->value('id'), 'name' => 'Burger', 'quantity' => 1, 'amount' => '2.00']], 'created_by' => $this->admin->id, 'approved_by' => $this->admin->id]);
        $this->api('GET', '/kitchen/orders', [], $token)->assertJsonPath('orders.0.items.0.quantity', 3)->assertJsonPath('orders.0.items.0.refunded', 1);
    }

    public function test_an_online_order_reaches_the_kitchen_and_the_customer_follows_it(): void
    {
        $token = $this->linked();
        $online = $this->paidDelivery();
        $this->context()->set($this->tenant, $this->shop);
        $this->api('GET', '/kitchen/orders', [], $token)->assertJsonCount(0, 'orders'); // the shop has not accepted it yet
        $this->service()->accept($online, $this->admin);

        $row = $this->api('GET', '/kitchen/orders', [], $token)->assertJsonCount(1, 'orders')->json('orders.0');
        $this->assertSame(['W-0001', 'Delivery', false, 'Sam Example', true], [$row['order_no'], $row['type'], $row['unpaid'], $row['online']['name'], $row['online']['delivery']]);
        $this->assertNotNull($row['online']['due_at']);
        $stages = [];
        foreach (['pending', 'preparing', 'ready'] as $from) {
            $this->api('POST', "/kitchen/orders/{$row['id']}/move", ['from' => $from, 'by' => 1], $token)->assertOk();
            $stages[] = (new TrackedOrder($online->fresh()->load(['order', 'shop'])))->stage();
        }
        $this->assertSame(['preparing', 'ready', 'out'], $stages);
    }

    public function test_orders_of_another_shop_or_brand_cannot_be_seen_or_moved(): void
    {
        $token = $this->linked();
        $this->context()->set($this->tenant);
        $foreign = [$this->makeOrder($this->makeShop('MAN'), [])];
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $foreign[] = $this->context()->runAs($rival, fn () => $this->makeOrder($this->makeShop('RIV'), []));
        $this->context()->setShop($this->shop);

        $this->api('GET', '/kitchen/orders', [], $token)->assertOk()->assertJsonCount(0, 'orders');
        foreach ($foreign as $order) {
            $this->api('POST', "/kitchen/orders/{$order->id}/move", ['from' => 'pending', 'by' => 1], $token)->assertNotFound();
            $this->api('POST', "/kitchen/orders/{$order->id}/seen", [], $token)->assertNotFound();
        }
        $this->assertSame(2, $this->context()->withoutTenant(fn () => Order::where('status', OrderStatus::Pending)->count()));
    }

    public function test_each_app_only_opens_its_own_routes(): void
    {
        $kitchen = $this->linked();
        $order = $this->newOrder();
        foreach ([['GET', '/pos/bundle'], ['GET', '/pos/shops'], ['GET', '/pos/orders'], ['POST', '/pos/orders'], ['POST', "/pos/orders/{$order->id}/cancel"], ['GET', '/pos/online-orders']] as [$method, $path]) {
            $this->api($method, $path, [], $kitchen)->assertForbidden()->assertJsonPath('reason', 'wrong_app');
        }

        $till = Till::create(['name' => 'Front', 'code' => 'T1'])->refresh();
        $pos = $this->login(['app' => 'pos', 'device_id' => (string) Str::uuid()])->json('token');
        $this->api('GET', '/kitchen/shops', [], $pos)->assertForbidden()->assertJsonPath('reason', 'wrong_app');
        $this->api('POST', '/kitchen/link', ['shop_id' => $this->shop->id], $pos)->assertForbidden();
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $till->id], $pos)->assertOk();
        foreach ([['GET', '/kitchen/orders'], ['POST', "/kitchen/orders/{$order->id}/move"], ['POST', "/kitchen/orders/{$order->id}/seen"]] as [$method, $path]) {
            $this->api($method, $path, ['from' => 'pending', 'by' => 1], $pos)->assertForbidden()->assertJsonPath('reason', 'wrong_app');
        }
        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
        $this->api('GET', '/pos/bundle', [], $pos)->assertOk();
    }

    public function test_a_shop_admin_sees_and_disconnects_the_screens_of_the_shop(): void
    {
        $token = $this->linked();
        $this->context()->set($this->tenant);
        $manchester = $this->makeShop('MAN');
        $foreign = Device::create(['shop_id' => $manchester->id, 'user_id' => $this->admin->id, 'app' => 'kitchen', 'uuid' => (string) Str::uuid(), 'name' => 'Far away', 'token_hash' => str_repeat('a', 64)]);
        $this->context()->setShop($this->shop);
        $this->api('GET', '/kitchen/orders', [], $token)->assertOk();

        $this->actingAs($this->admin, 'web');
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        Volt::test('shop.settings')->assertSee('Grill tablet')->assertSee('Fryline Kitchen 1.0.0')->assertDontSee('Far away')
            ->call('disconnect', Device::where('uuid', self::DEVICE)->sole()->id)->assertDontSee('Grill tablet');
        $this->api('GET', '/kitchen/orders', [], $token)->assertUnauthorized()->assertJsonPath('reason', 'signed_out');

        // Last, because Livewire's test helper leaves middleware off after an error.
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        $this->actingAs($this->admin, 'web');
        $this->expectException(ModelNotFoundException::class);
        Volt::test('shop.settings')->call('disconnect', $foreign->id);
    }

    public function test_access_ends_with_the_sign_in_the_manager_or_the_shop(): void
    {
        $refused = fn (string $token, int $status, string $reason) => $this->api('GET', '/kitchen/orders', [], $token)->assertStatus($status)->assertJsonPath('reason', $reason);
        $this->api('GET', '/kitchen/orders')->assertUnauthorized();
        $token = $this->login()->json('token');
        $this->travel(61)->minutes();
        $this->api('GET', '/kitchen/shops', [], $token)->assertUnauthorized();

        $old = $this->linked();
        $token = $this->linked();
        $refused($old, 401, 'signed_out');
        $this->admin->shops()->detach();
        $refused($token, 403, 'no_access');
        $this->admin->assignToShop($this->shop);
        $this->admin->update(['is_active' => false]);
        $refused($token, 403, 'no_access');
        $this->admin->update(['is_active' => true]);
        Shop::whereKey($this->shop->id)->update(['is_active' => false]);
        $refused($token, 403, 'no_access');
        Shop::whereKey($this->shop->id)->update(['is_active' => true]);
        $this->tenant->update(['is_active' => false]);
        $refused($token, 403, 'suspended');
        $this->tenant->update(['is_active' => true]);
        $this->api('POST', '/logout', [], $token)->assertOk();
        $refused($token, 401, 'signed_out');
    }
}
