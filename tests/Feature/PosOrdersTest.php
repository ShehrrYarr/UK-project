<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Shop;
use App\Models\Till;
use App\Models\User;
use App\Services\DeliveryService;
use App\Services\KitchenService;
use App\Services\OrderPricer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** What POS 1.1 added: unlocking by PIN alone, refunds by anyone, all orders as a table, and the page of online orders. */
class PosOrdersTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const DEVICE = '22222222-2222-4222-8222-222222222222';

    private User $cashier;

    private string $token;

    private int $shift;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
        $this->givePin($this->admin, '9001');
        $this->cashier = $this->person(UserRole::Cashier, '1001', $this->shop, ['name' => 'Priya Patel']);
        $this->token = $this->till(self::DEVICE, 'T1');
        $this->shift = $this->api('POST', '/pos/shifts', ['till_id' => Till::where('code', 'T1')->value('id'), 'cashier_id' => $this->cashier->id, 'opening_cash' => 10000])->assertCreated()->json('id');
    }

    private function givePin(User $user, string $pin): void
    {
        $user->setPin($pin);
        $user->save();
    }

    private function person(UserRole $role, string $pin, ?Shop $shop = null, array $attributes = []): User
    {
        $user = $this->makeUser($role, $shop, $attributes);
        $this->givePin($user, $pin);

        return $user;
    }

    /** As stored before PINs could be looked up. */
    private function forgetLookups(): void
    {
        User::query()->toBase()->update(['pin_lookup' => null]);
    }

    private function till(string $device, string $code): string
    {
        $till = Till::create(['name' => $code, 'code' => $code])->refresh();
        $token = $this->api('POST', '/login', ['app' => 'pos', 'brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => $device, 'device_name' => $code], '')->assertCreated()->json('token');
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $till->id], $token)->assertOk();

        return $token;
    }

    private function api(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null]);
        $token ??= $this->token;
        $response = $this->json($method, "/api/v1{$path}", $data, $token === '' ? [] : ['Authorization' => "Bearer {$token}"]);
        $this->context()->set($this->tenant, $this->shop);
        URL::defaults(['tenant_slug' => 'grill-house']);

        return $response;
    }

    private function pin(string $pin, ?string $token = null): TestResponse
    {
        return $this->api('POST', '/pos/pin', ['pin' => $pin], $token);
    }

    private function sell(array $changes = []): array
    {
        $bundle = $this->api('GET', '/pos/bundle')->json();
        $cart = ['order_type' => $changes['order_type'] ?? 'takeaway', 'items' => [['item_id' => $this->burger->id, 'quantity' => 1, 'modifiers' => []]], 'discount_id' => null, 'fee_ids' => []];
        $total = app(OrderPricer::class)->price($bundle['menu'], $cart)['total'];

        return $this->api('POST', '/pos/orders', $changes + $cart + ['uuid' => (string) Str::uuid(), 'shift_id' => $this->shift, 'cashier_id' => $this->cashier->id, 'order_no' => sprintf('T1-%04d', ++$this->number),
            'menu_hash' => $bundle['menu_hash'], 'offline' => false, 'placed_at' => now()->toIso8601String(), 'total' => $total, 'notes' => null, 'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total]]])->assertCreated()->json();
    }

    private function onWebsite(callable $action): mixed
    {
        $this->context()->set($this->tenant);
        $result = $action();
        $this->context()->set($this->tenant, $this->shop);

        return $result;
    }

    private function pickup(): OnlineOrder
    {
        return $this->onWebsite(function () {
            $this->choose();

            return OnlineOrder::where('token', $this->send($this->basket())->assertOk()->json('token'))->sole();
        });
    }

    public function test_the_pin_alone_unlocks_the_till(): void
    {
        $owner = $this->person(UserRole::SuperAdmin, '5555');
        $elsewhere = $this->person(UserRole::Cashier, '2002', $this->makeShop('MAN'));
        $this->pin('1001')->assertOk()->assertExactJson(['id' => $this->cashier->id, 'name' => 'Priya Patel', 'role' => 'cashier']);
        $this->pin('9001')->assertOk()->assertJsonPath('id', $this->admin->id);
        $this->pin('5555')->assertOk()->assertJsonPath('id', $owner->id);
        $this->pin('2002')->assertUnprocessable()->assertJsonPath('reason', 'pin_wrong');
        $this->cashier->update(['is_active' => false]);
        $this->pin('1001')->assertUnprocessable();
        $this->assertStringNotContainsString($elsewhere->refresh()->pin_lookup, json_encode($this->api('GET', '/pos/bundle')->json()));

        // POS 1.0 names the person.
        $this->api('POST', '/pos/pin', ['user_id' => $this->admin->id, 'pin' => '9001'])->assertOk()->assertJsonPath('id', $this->admin->id);
        $this->api('POST', '/pos/pin', ['user_id' => $this->admin->id, 'pin' => '5555'])->assertUnprocessable();
    }

    public function test_wrong_pins_stop_only_that_till(): void
    {
        $other = $this->till('33333333-3333-4333-8333-333333333333', 'T2');
        foreach (range(1, 4) as $try) {
            $this->pin('0000')->assertUnprocessable();
        }
        $this->pin('1001')->assertOk(); // starts the count again
        $order = $this->sell();
        $refund = ['shift_id' => $this->shift, 'pin' => '0000', 'items' => [['id' => $order['lines'][0]['id'], 'quantity' => 1]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true];
        foreach (range(1, 3) as $try) {
            $this->pin('0000')->assertUnprocessable();
        }
        foreach (range(1, 2) as $try) {
            $this->api('POST', "/pos/orders/{$order['id']}/refund", $refund)->assertUnprocessable()->assertJsonPath('reason', 'pin_wrong');
        }
        $this->pin('1001')->assertStatus(429)->assertJsonPath('reason', 'pin_locked')->assertJsonPath('message', 'Too many wrong PINs. Try again in 1 minute.');
        $this->api('POST', "/pos/orders/{$order['id']}/refund", ['pin' => '1001'] + $refund)->assertStatus(429);
        $this->pin('1001', $other)->assertOk();
        $this->travel(61)->seconds();
        $this->pin('1001')->assertOk();

        // Whoever keeps guessing waits longer.
        foreach (range(1, 2) as $round) {
            foreach (range(1, 5) as $try) {
                $this->pin('0000')->assertUnprocessable();
            }
            $this->pin('1001')->assertStatus(429);
            $this->travel($round === 1 ? 61 : 600)->seconds();
        }
        $this->pin('1001')->assertStatus(429);
    }

    public function test_pins_from_before_are_found_and_shared_ones_are_noticed(): void
    {
        $twin = $this->person(UserRole::Cashier, '7777', $this->shop);
        $this->person(UserRole::ShopAdmin, '7777', $this->shop);
        $this->forgetLookups();
        $this->pin('1001')->assertOk()->assertJsonPath('id', $this->cashier->id);
        $this->assertNotNull($this->cashier->refresh()->pin_lookup);
        $this->assertNull($twin->refresh()->pin_lookup);
        $this->pin('7777')->assertConflict()->assertJsonPath('reason', 'pin_shared');
        // Naming the person still works on POS 1.0.
        $this->api('POST', '/pos/pin', ['user_id' => $twin->id, 'pin' => '7777'])->assertOk();
        $this->pin('7777')->assertConflict();
    }

    public function test_two_people_of_a_branch_cannot_have_one_pin(): void
    {
        $leeds = $this->makeShop('LDS');
        $owner = $this->person(UserRole::SuperAdmin, '5555');
        $this->forgetLookups();
        $this->onWebsite(function () use ($leeds, $owner) {
            $this->actingAs($owner, 'web');
            $new = fn (string $email, string $pin, Shop $shop, string $role = 'cashier') => Volt::test('tenant.staff')->call('edit')
                ->set('form', ['name' => 'New', 'email' => $email, 'role' => $role, 'shops' => [(string) $shop->id], 'password' => 'password', 'pin' => $pin, 'is_active' => true])->call('save');
            $new('a@example.com', '1001', $this->shop)->assertHasErrors('form.pin')->assertSee('already has this PIN');
            $new('a@example.com', '5555', $leeds)->assertHasErrors('form.pin'); // the Super Admin belongs to every branch
            $new('a@example.com', '1001', $leeds)->assertHasNoErrors(); // another branch
            $new('b@example.com', '1001', $leeds, 'shop_admin')->assertHasErrors('form.pin');
            $new('b@example.com', '1002', $leeds, 'super_admin')->assertHasNoErrors();
            $new('c@example.com', '1001', $leeds, 'super_admin')->assertHasErrors('form.pin');

            // Not only when a PIN is typed: also with another branch, or when someone comes back.
            $ann = User::where('email', 'a@example.com')->sole();
            $edit = Volt::test('tenant.staff')->call('edit', $ann->id);
            $edit->set('form.name', 'Ann')->call('save')->assertHasNoErrors();
            $edit->call('edit', $ann->id)->set('form.shops', [(string) $leeds->id, (string) $this->shop->id])->call('save')->assertHasErrors('form.pin');
            $this->assertSame([$leeds->id], $ann->shops()->pluck('shops.id')->all());
            $edit->call('edit', $ann->id)->set('form.is_active', false)->call('save')->assertHasNoErrors();
            $new('d@example.com', '1001', $leeds)->assertHasNoErrors();
            $edit->call('edit', $ann->id)->set('form.is_active', true)->call('save')->assertHasErrors('form.pin');
        });

        // The same PIN in another brand is nobody's business.
        $theirs = $this->context()->runAs($this->makeTenant('other-brand'), fn () => $this->person(UserRole::Cashier, '1001', $this->makeShop('OTH')));
        $this->assertNotSame($this->cashier->refresh()->pin_lookup, $theirs->pin_lookup);
        $this->assertTrue(Hash::check('1001', $theirs->pin_code));
        $this->pin('1001')->assertOk()->assertJsonPath('id', $this->cashier->id);
    }

    public function test_a_cashier_refunds_and_cancels_under_their_own_name(): void
    {
        $sam = $this->person(UserRole::Cashier, '1002', $this->shop, ['name' => 'Sam Hill']);
        $this->shop->update(['allow_pay_later' => true]);
        $order = $this->sell();
        $body = ['shift_id' => $this->shift, 'pin' => '1002', 'items' => [['id' => $order['lines'][0]['id'], 'quantity' => 1]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true];
        $this->api('POST', "/pos/orders/{$order['id']}/refund", $body)->assertOk()->assertJsonPath('refunds.0.by', 'Sam Hill')->assertJsonPath('payment_status', 'refunded');
        $refund = Order::findOrFail($order['id'])->refunds()->sole();
        $this->assertSame([$sam->id, $sam->id], [$refund->created_by, $refund->approved_by]);

        $unpaid = $this->sell(['order_type' => 'eat_in', 'payments' => []]);
        $this->api('POST', "/pos/orders/{$unpaid['id']}/cancel", ['pin' => '1002', 'reason' => 'Left', 'prepared' => false])->assertOk()->assertJsonPath('cancel_reason', 'Left (cancelled by Sam Hill)');

        // The old way still needs a manager.
        $third = $this->sell();
        $old = ['cashier_id' => $this->cashier->id, 'items' => [['id' => $third['lines'][0]['id'], 'quantity' => 1]]] + $body;
        $this->api('POST', "/pos/orders/{$third['id']}/refund", ['manager_id' => $sam->id] + $old)->assertUnprocessable();
        $this->api('POST', "/pos/orders/{$third['id']}/refund", ['manager_id' => $this->admin->id, 'pin' => '9001'] + $old)->assertOk()->assertJsonPath('refunds.0.by', 'Priya Patel');

        $report = $this->api('GET', "/pos/shifts/{$this->shift}")->assertOk()->json('refunds');
        $this->assertSame([['T1-0001', 'cash', '5.50', 'Cold', 'Sam Hill'], ['T1-0003', 'cash', '5.50', 'Cold', 'Priya Patel']],
            array_map(fn ($row) => [$row['order_no'], $row['method'], $row['amount'], $row['reason'], $row['by']], $report));
        $this->actingAs($this->admin, 'web');
        Volt::test('shop.orders')->assertSee('refunded by Sam Hill')->assertSee('Left (cancelled by Sam Hill)');
    }

    public function test_a_cashier_refunds_an_order_paid_online(): void
    {
        $online = $this->onWebsite(fn () => $this->acceptedDelivery(tip: 100));
        $line = $online->order->items()->whereNull('parent_id')->sole();
        $this->api('POST', "/pos/orders/{$online->order_id}/refund", ['shift_id' => $this->shift, 'pin' => '1001', 'items' => [['id' => $line->id, 'quantity' => 2]], 'method' => 'card', 'reason' => 'Late', 'prepared' => true])
            ->assertOk()->assertJsonPath('refunds.0.method', 'online')->assertJsonPath('refunds.0.by', 'Priya Patel');
        $this->assertTrue($online->refresh()->tip_refunded);
    }

    public function test_the_overview_filters_and_pages_all_orders_of_the_branch(): void
    {
        $this->shop->update(['allow_pay_later' => true]);
        $old = $this->sell();
        Order::whereKey($old['id'])->update(['business_date' => '2025-03-01', 'placed_at' => '2025-03-01 12:00:00']);
        $eatIn = $this->sell(['order_type' => 'eat_in', 'payments' => []]);
        $cancelled = $this->sell(['order_type' => 'eat_in', 'payments' => []]);
        $this->api('POST', "/pos/orders/{$cancelled['id']}/cancel", ['pin' => '1001', 'reason' => 'Left', 'prepared' => false])->assertOk();
        $delivery = $this->onWebsite(fn () => $this->acceptedDelivery(tip: 150));
        $app = $this->pickup();
        $this->service()->accept($app, null);
        $app->update(['placed_with' => 'app']);
        $before = $this->pickup();
        $this->service()->accept($before, $this->cashier);
        $before->update(['placed_with' => null]);
        $kiosk = $this->sell();
        Order::whereKey($kiosk['id'])->update(['order_source' => 'kiosk', 'created_by' => null]);

        // Another branch's order must never appear.
        $leeds = $this->makeShop('LDS');
        Order::withoutGlobalScopes()->whereKey($old['id'])->first()->replicate()->forceFill(['shop_id' => $leeds->id, 'shift_id' => null, 'client_uuid' => (string) Str::uuid(), 'order_no' => 'T9-0001'])->saveQuietly();

        $find = fn (array $filters) => $this->api('GET', '/pos/orders/overview?'.http_build_query($filters))->assertOk();
        $ids = fn (array $filters) => collect($find($filters)->json('orders'))->pluck('id')->sort()->values()->all();
        $online = [$delivery->order_id, $app->refresh()->order_id, $before->refresh()->order_id];
        $all = $find([])->assertJson(['page' => 1, 'pages' => 1, 'total' => 7, 'unpaid' => 3]);
        $this->assertSame($old['id'], collect($all->json('orders'))->last()['id']);
        $this->assertSame($old['id'], $find(['sort' => 'asc'])->json('orders.0.id'));
        $this->assertSame([], $ids(['q' => 'T9']));
        foreach ([
            [['from' => '2025-03-01', 'to' => '2025-03-01'], [$old['id']]],
            [['q' => 'T1-0002', 'staff' => ''], [$eatIn['id']]],
            [['payment' => 'unpaid'], [$eatIn['id'], $online[1], $online[2]]],
            [['payment' => 'paid'], [$old['id'], $online[0], $kiosk['id']]],
            [['payment' => 'refunded'], []],
            [['source' => 'till'], [$old['id'], $eatIn['id'], $cancelled['id']]],
            [['source' => 'website'], [$online[0]]],
            [['source' => 'app'], [$online[1]]],
            [['source' => 'kiosk'], [$kiosk['id']]],
            [['service' => 'eat_in'], [$eatIn['id'], $cancelled['id']]],
            [['service' => 'takeaway'], [$old['id'], $kiosk['id']]],
            [['service' => 'pickup'], [$online[1], $online[2]]],
            [['service' => 'delivery'], [$online[0]]],
            [['staff' => $this->admin->id], [$online[0]]],
            [['method' => 'online'], [$online[0]]],
            [['method' => 'cash'], [$old['id'], $kiosk['id']]],
            [['status' => 'cancelled'], [$cancelled['id']]],
            [['status' => 'out'], []],
            [['status' => 'new', 'service' => 'delivery'], [$online[0]]],
        ] as [$filters, $expected]) {
            $this->assertEqualsCanonicalizing($expected, $ids($filters), json_encode($filters));
        }

        $row = $find(['service' => 'delivery'])->json('orders.0');
        $this->assertSame(['website', 'delivery', 'new', $this->admin->name, 'paid', ['online'], 1350, 0, 150], [$row['source'], $row['service'], $row['status'], $row['staff'], $row['payment_status'], $row['methods'], $row['total'], $row['refunded'], $row['tip']]);
        $this->assertSame($row['order_no'], $row['receipt']['order_no']);
        $this->assertSame('online', $find(['staff' => $this->cashier->id, 'service' => 'pickup'])->json('orders.0.source'));

        app(DeliveryService::class)->leave($delivery);
        $this->assertSame([[$online[0]], []], [$ids(['status' => 'out']), $ids(['status' => 'done'])]);
        $this->assertSame('out', $find(['status' => 'out'])->json('orders.0.status'));
        app(DeliveryService::class)->deliver($delivery);
        $this->assertSame([[], [$online[0]]], [$ids(['status' => 'out']), $ids(['status' => 'done'])]);

        Order::whereKey($old['id'])->first()->replicate(['id'])->forceFill(['client_uuid' => (string) Str::uuid(), 'order_no' => 'T1-0901'])->saveQuietly();
        foreach (range(902, 904) as $number) {
            Order::whereKey($old['id'])->first()->replicate()->forceFill(['client_uuid' => (string) Str::uuid(), 'order_no' => "T1-0{$number}"])->saveQuietly();
        }
        $find([])->assertJson(['pages' => 2, 'total' => 11])->assertJsonCount(10, 'orders');
        $find(['page' => 2])->assertJson(['page' => 2])->assertJsonCount(1, 'orders');
        $find(['page' => 9, 'per_page' => 50])->assertJson(['page' => 1])->assertJsonCount(11, 'orders');
        $this->api('GET', '/pos/orders/overview?per_page=1000')->assertUnprocessable();
        $this->api('GET', '/pos/orders/overview?from=yesterday')->assertUnprocessable();
    }

    public function test_orders_remember_whether_they_came_from_the_website_or_the_app(): void
    {
        $this->assertSame('web', $this->pickup()->placed_with);
        $answer = $this->api('POST', "/store/grill-house/shops/{$this->shop->id}/orders", $this->basket(), '');
        $this->assertSame('app', OnlineOrder::where('token', $answer->assertSuccessful()->json('token'))->sole()->placed_with);
    }

    public function test_online_orders_are_followed_to_the_end(): void
    {
        $pickup = $this->pickup();
        $rejected = $this->pickup();
        $this->api('GET', '/pos/online-orders/board')->assertOk()->assertExactJson(['active' => [], 'finished' => [], 'auto_accept' => false, 'paused_until' => null]);
        $this->api('GET', '/pos/online-orders')->assertJsonPath('0.id', $pickup->id)->assertJsonPath('0.seconds_total', 300);
        $this->service()->reject($rejected, 'Too busy');
        $this->service()->accept($pickup, $this->cashier);
        $delivery = $this->onWebsite(fn () => $this->acceptedDelivery(tip: 150));

        $board = $this->api('GET', '/pos/online-orders/board')->assertOk()->json();
        $this->assertEqualsCanonicalizing([[$pickup->id, 'accepted', ['ready'], false], [$delivery->id, 'accepted', ['ready'], false]], array_map(fn ($row) => [$row['id'], $row['stage'], $row['steps'], $row['late']], $board['active']));
        $this->assertEquals([$pickup->id => 0, $delivery->id => 150], array_column($board['active'], 'tip', 'id'));
        $this->assertSame([[$rejected->id, 'rejected', [], 'Too busy', null]], array_map(fn ($row) => [$row['id'], $row['stage'], $row['steps'], $row['reason'], $row['receipt']], $board['finished']));

        $move = fn (OnlineOrder $online, string $to) => $this->api('POST', "/pos/online-orders/{$online->id}/move", ['cashier_id' => $this->cashier->id, 'to' => $to]);
        $move($pickup, 'collected')->assertConflict()->assertJsonPath('reason', 'not_possible');
        $move($pickup, 'ready')->assertOk()->assertJson(['stage' => 'ready', 'steps' => ['collected']])->assertJsonPath('receipt.id', $pickup->refresh()->order_id);
        $move($pickup, 'ready')->assertConflict(); // the other till was faster
        $this->assertSame(OrderStatus::Ready, app(KitchenService::class)->orders()->firstWhere('id', $pickup->order_id)->status);
        $move($pickup, 'out')->assertConflict();
        $move($pickup, 'collected')->assertOk()->assertJson(['stage' => 'done', 'steps' => []]);
        $this->assertNotNull($pickup->order()->sole()->completed_at);

        $move($delivery, 'ready')->assertOk()->assertJsonPath('steps', ['out']);
        $move($delivery, 'out')->assertOk()->assertJson(['stage' => 'out', 'steps' => ['delivered']]);
        $move($delivery, 'delivered')->assertOk()->assertJson(['stage' => 'done', 'steps' => []]);
        $this->assertNotNull($delivery->refresh()->delivered_at);
        $this->api('GET', '/pos/online-orders/board')->assertJsonCount(0, 'active')->assertJsonCount(3, 'finished');

        // The courier's own messages finish an order that has one.
        $courier = $this->onWebsite(fn () => $this->acceptedDelivery());
        $courier->update(['courier' => 'uber', 'courier_status' => 'pending', 'courier_ref' => 'x']);
        $move($courier, 'ready')->assertOk()->assertJsonPath('steps', []);
        $move($courier, 'out')->assertConflict();

        $move($rejected, 'ready')->assertConflict();
        $this->api('POST', "/pos/online-orders/{$courier->id}/move", ['cashier_id' => 999999, 'to' => 'ready'])->assertForbidden();
        $leeds = $this->makeShop('LDS');
        OnlineOrder::withoutGlobalScopes()->whereKey($rejected->id)->toBase()->update(['shop_id' => $leeds->id]);
        $move($rejected, 'ready')->assertNotFound();
        $this->travel(2)->hours();
        $this->assertTrue($this->api('GET', '/pos/online-orders/board')->json('active.0.late'));
    }

    public function test_automatically_accepted_orders_are_on_the_board_and_ring_until_someone_acts(): void
    {
        $this->shop->update(['auto_accept' => true]);
        $online = $this->pickup();
        $this->shop->update(['online_paused_until' => now()->addHour()]);
        $this->assertMatchesRegularExpression('/^\d\d:\d\d$/', $this->api('GET', '/pos/online-orders/board')->json('paused_until'));
        $this->shop->update(['online_paused_until' => null]);
        $this->assertSame(OnlineOrderState::Accepted, $online->state);
        $this->api('GET', '/pos/online-orders')->assertJsonCount(1)->assertJsonPath('0.seconds_total', null);
        $this->api('GET', '/pos/online-orders/board')->assertJson(['auto_accept' => true])->assertJsonPath('active.0.id', $online->id);
        $this->api('POST', "/pos/online-orders/{$online->id}/move", ['cashier_id' => $this->cashier->id, 'to' => 'ready'])->assertOk();
        $this->api('GET', '/pos/online-orders')->assertJsonCount(0);
    }

    public function test_the_browser_till_works_by_pin_alone_too(): void
    {
        $order = $this->sell();
        $url = "/grill-house/shops/{$this->shop->id}/pos";
        $send = function (string $path, array $data) use ($url) {
            $answer = $this->actingAs($this->cashier, 'web')->postJson($url.$path, $data);
            $this->context()->set($this->tenant, $this->shop);
            URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);

            return $answer;
        };
        $send('/pin', ['pin' => '9001'])->assertUnprocessable(); // no device
        $send('/pin', ['pin' => '9001', 'device_id' => self::DEVICE])->assertOk()->assertJsonPath('id', $this->admin->id);
        $send("/orders/{$order['id']}/refund", ['shift_id' => $this->shift, 'device_id' => self::DEVICE, 'pin' => '1001', 'items' => [['id' => $order['lines'][0]['id'], 'quantity' => 1]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true])
            ->assertOk()->assertJsonPath('refunds.0.by', 'Priya Patel');
        // Making up a new device for every guess does not help.
        foreach (range(1, 5) as $try) {
            $send('/pin', ['pin' => '0000', 'device_id' => (string) Str::uuid()])->assertUnprocessable();
        }
        $send('/pin', ['pin' => '1001', 'device_id' => (string) Str::uuid()])->assertStatus(429);
        $this->actingAs($this->cashier, 'web')->get($url)->assertOk()->assertSee('Enter your PIN')->assertSee('Your PIN')->assertDontSee('Manager PIN');
    }
}
