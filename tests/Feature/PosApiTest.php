<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Device;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\Till;
use App\Models\User;
use App\Services\OrderPricer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** /api/v1, as the till app uses it. PosTest covers the selling rules, which are the same code. */
class PosApiTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const DEVICE = '22222222-2222-4222-8222-222222222222';

    private User $cashier;

    private Till $till;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
        $this->admin->setPin('9001');
        $this->admin->save();
        $this->cashier = $this->makeUser(UserRole::Cashier, $this->shop);
        $this->cashier->setPin('1001');
        $this->cashier->save();
        $this->till = Till::create(['name' => 'Front', 'code' => 'T1'])->refresh();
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
        return $this->api('POST', '/login', $changes + ['app' => 'pos', 'brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => self::DEVICE, 'device_name' => 'Counter tablet']);
    }

    private function linked(string $device = self::DEVICE, ?Till $till = null): string
    {
        $token = $this->login(['device_id' => $device])->assertCreated()->json('token');
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => ($till ?? $this->till)->id], $token)->assertOk();

        return $token;
    }

    private function openShift(string $token): int
    {
        return $this->api('POST', '/pos/shifts', ['till_id' => $this->till->id, 'cashier_id' => $this->cashier->id, 'opening_cash' => 10000], $token)->assertCreated()->json('id');
    }

    private function sale(string $token, int $shift, array $changes = []): array
    {
        $bundle = $this->api('GET', '/pos/bundle', [], $token)->assertOk()->json();
        $cart = ['order_type' => 'takeaway', 'items' => [['item_id' => $this->burger->id, 'quantity' => 2, 'modifiers' => []]], 'discount_id' => null, 'fee_ids' => []];
        $total = app(OrderPricer::class)->price($bundle['menu'], $cart)['total'];

        return $changes + $cart + ['uuid' => (string) Str::uuid(), 'shift_id' => $shift, 'cashier_id' => $this->cashier->id, 'order_no' => 'T1-0001', 'menu_hash' => $bundle['menu_hash'],
            'offline' => false, 'placed_at' => now()->toIso8601String(), 'total' => $total, 'notes' => null, 'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => 2000]]];
    }

    public function test_a_manager_sets_up_a_device_and_the_till_sells(): void
    {
        $login = $this->login()->assertCreated()->assertJsonPath('brand.name', 'Grill House');
        $token = $login->json('token');
        $this->assertDatabaseMissing('devices', ['token_hash' => $token]);
        $this->api('GET', '/pos/bundle', [], $token)->assertConflict()->assertJsonPath('reason', 'not_set_up');
        $this->api('GET', '/pos/shops', [], $token)->assertOk()->assertExactJson([['id' => $this->shop->id, 'name' => $this->shop->name,
            'tills' => [['id' => $this->till->id, 'name' => 'Front', 'code' => 'T1', 'shift_open' => false, 'taken' => false]]]]);
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $this->till->id], $token)->assertOk();
        $this->assertSame(self::DEVICE, $this->till->refresh()->device_id);
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $this->till->id], $token)->assertConflict();

        $bundle = $this->api('GET', '/pos/bundle', [], $token)->assertOk()->json();
        $this->assertSame([$this->till->id, null, $this->shop->name, true], [$bundle['till']['id'], $bundle['till']['shift'], $bundle['shop']['name'], $bundle['online_orders']]);
        $this->assertStringNotContainsString(self::DEVICE, json_encode($bundle));
        $this->assertArrayNotHasKey('tills', $bundle);
        $this->assertArrayNotHasKey('csrf', $bundle);
        $staff = collect($bundle['staff'])->keyBy('id');
        $this->assertNotNull($staff[$this->cashier->id]['pin']);
        $this->assertNull($staff[$this->admin->id]['pin']);
        $this->api('GET', '/pos/bundle?menu_hash='.$bundle['menu_hash'], [], $token)->assertOk()->assertJsonPath('menu', null)->assertJsonPath('menu_hash', $bundle['menu_hash']);

        $this->api('POST', '/pos/pin', ['user_id' => $this->cashier->id, 'pin' => '1001'], $token)->assertOk()->assertJsonPath('name', $this->cashier->name);
        $shift = $this->openShift($token);
        $sale = $this->sale($token, $shift);
        $first = $this->api('POST', '/pos/orders', $sale, $token)->assertCreated()->assertJsonPath('total', 1100)->assertJsonPath('payments.0.change', 900)->json();
        // The answer was lost, so the app sends the same sale again, now as an offline one.
        $this->api('POST', '/pos/orders', ['offline' => true] + $sale, $token)->assertOk()->assertJsonPath('id', $first['id']);
        $this->assertSame(1, Order::count());
        $this->assertSame('800.0000', ShopStock::where('ingredient_id', $this->beef->id)->value('quantity'), 'Stock leaves once.');

        $this->api('POST', "/pos/shifts/{$shift}/cash", ['cashier_id' => $this->cashier->id, 'type' => 'out', 'amount' => 500, 'reason' => 'Milk'], $token)->assertOk()->assertJsonPath('expected_cash', '106.00');
        $this->api('POST', "/pos/orders/{$first['id']}/refund", ['shift_id' => $shift, 'cashier_id' => $this->cashier->id, 'manager_id' => $this->cashier->id, 'pin' => '1001',
            'items' => [['id' => $first['lines'][0]['id'], 'quantity' => 1]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true], $token)->assertUnprocessable()->assertJsonPath('reason', 'pin_wrong');
        $this->api('POST', "/pos/orders/{$first['id']}/refund", ['shift_id' => $shift, 'cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id, 'pin' => '9001',
            'items' => [['id' => $first['lines'][0]['id'], 'quantity' => 1]], 'method' => 'cash', 'reason' => 'Cold', 'prepared' => true], $token)->assertOk()->assertJsonPath('refunds.0.amount', 550);
        $this->api('GET', '/pos/orders?q=T1-0001', [], $token)->assertOk()->assertJsonCount(1)->assertJsonPath('0.payment_status', 'partially_refunded');
        $this->api('POST', "/pos/shifts/{$shift}/close", ['cashier_id' => $this->cashier->id, 'actual_cash' => 10050], $token)->assertOk()->assertJson(['type' => 'Z', 'difference' => '0.00']);
        $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['order_no' => 'T1-0002']), $token)->assertConflict()->assertJsonPath('reason', 'shift_closed');
    }

    public function test_pay_later_orders_are_paid_and_cancelled(): void
    {
        $this->shop->update(['allow_pay_later' => true]);
        $token = $this->linked();
        $shift = $this->openShift($token);
        $id = $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['order_type' => 'eat_in', 'total' => 1200, 'payments' => []]), $token)->assertCreated()->json('id');
        $this->api('POST', "/pos/orders/{$id}/pay", ['shift_id' => $shift, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'cash', 'amount' => 200], ['method' => 'card', 'amount' => 1000]]], $token)
            ->assertOk()->assertJsonPath('payment_status', 'paid');
        $id = $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['order_no' => 'T1-0002', 'order_type' => 'eat_in', 'total' => 1200, 'payments' => []]), $token)->assertCreated()->json('id');
        $this->api('POST', "/pos/orders/{$id}/cancel", ['cashier_id' => $this->cashier->id, 'manager_id' => $this->admin->id, 'pin' => '9001', 'reason' => 'Left', 'prepared' => false], $token)->assertOk();
        $this->assertSame([OrderStatus::Cancelled, PaymentStatus::Unpaid], [Order::find($id)->status, Order::find($id)->payment_status]);
    }

    public function test_an_offline_sale_keeps_its_price_when_the_menu_changes(): void
    {
        $token = $this->linked();
        $shift = $this->openShift($token);
        $sale = $this->sale($token, $shift);
        $this->burger->update(['price_takeaway' => '7.00']);
        $this->api('POST', '/pos/orders', $sale, $token)->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $this->api('POST', '/pos/orders', ['offline' => true] + $sale, $token)->assertCreated()->assertJsonPath('total', 1100);
        $this->assertNull(Order::sole()->review_reason);
    }

    public function test_only_managers_of_the_brand_can_sign_a_device_in(): void
    {
        $this->login(['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->login(['email' => $this->cashier->email])->assertForbidden()->assertJsonPath('reason', 'no_access');
        $this->login(['email' => $this->makeUser(UserRole::Kitchen, $this->shop)->email])->assertForbidden();
        $this->login(['brand' => 'nobody'])->assertNotFound()->assertJsonPath('reason', 'unknown_brand');
        $this->login(['app' => 'toaster'])->assertUnprocessable();
        $this->login(['device_id' => 'tablet'])->assertUnprocessable();

        // The same person does not exist in another brand.
        $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $this->login(['brand' => 'rival'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, Device::count());

        $this->admin->update(['is_active' => false]);
        $this->login()->assertUnprocessable();
        $this->admin->update(['is_active' => true]);
        $this->tenant->update(['is_active' => false]);
        $this->login()->assertForbidden()->assertJsonPath('reason', 'suspended');
    }

    public function test_password_guesses_are_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login(['password' => "guess-{$i}"])->assertUnprocessable();
        }
        $this->login()->assertUnprocessable();
        $this->assertSame(0, Device::count());
    }

    public function test_a_till_belongs_to_one_shop_brand_and_device(): void
    {
        $this->context()->set($this->tenant);
        $manchester = $this->makeShop('MAN');
        $foreignTill = Till::create(['shop_id' => $manchester->id, 'name' => 'M', 'code' => 'T1'])->refresh();
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        [$rivalShop, $rivalTill] = $this->context()->runAs($rival, function () {
            $shop = $this->makeShop('RIV');

            return [$shop, Till::create(['shop_id' => $shop->id, 'name' => 'R', 'code' => 'T1'])->refresh()];
        });
        $this->context()->setShop($this->shop);

        $token = $this->login()->json('token');
        $this->api('GET', '/pos/shops', [], $token)->assertOk()->assertJsonCount(1);
        $this->api('POST', '/pos/link', ['shop_id' => $manchester->id, 'till_id' => $foreignTill->id], $token)->assertForbidden();
        $this->api('POST', '/pos/link', ['shop_id' => $rivalShop->id, 'till_id' => $rivalTill->id], $token)->assertNotFound();
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $foreignTill->id], $token)->assertNotFound();
        $this->assertNull($foreignTill->refresh()->device_id);

        $this->till->update(['device_id' => (string) Str::uuid()]);
        $this->api('GET', '/pos/shops', [], $token)->assertJsonPath('0.tills.0.taken', true);
        $this->api('POST', '/pos/link', ['shop_id' => $this->shop->id, 'till_id' => $this->till->id], $token)->assertConflict()->assertJsonPath('reason', 'till_taken');
        $this->assertNull(Device::sole()->shop_id);
    }

    public function test_records_of_another_shop_or_brand_cannot_be_used(): void
    {
        $token = $this->linked();
        $shift = $this->openShift($token);
        $online = $this->order();
        $this->context()->set($this->tenant);
        $foreign = [$this->foreignRecords($this->makeShop('MAN'), $this->admin)];
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $foreign[] = $this->context()->runAs($rival, fn () => $this->foreignRecords($this->makeShop('RIV'), $this->makeUser(UserRole::SuperAdmin)));
        $this->context()->setShop($this->shop);

        foreach ($foreign as [$order, $foreignShift, $cashier]) {
            $this->api('GET', "/pos/shifts/{$foreignShift}", [], $token)->assertNotFound();
            $this->api('POST', "/pos/shifts/{$foreignShift}/close", ['cashier_id' => $this->cashier->id, 'actual_cash' => 0], $token)->assertNotFound();
            $this->api('POST', "/pos/orders/{$order}/pay", ['shift_id' => $shift, 'cashier_id' => $this->cashier->id, 'payments' => [['method' => 'card', 'amount' => 600]]], $token)->assertNotFound();
            $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['shift_id' => $foreignShift]), $token)->assertNotFound();
            $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['cashier_id' => $cashier]), $token)->assertForbidden();
            $this->api('POST', "/pos/online-orders/{$online->id}/accept", ['cashier_id' => $cashier, 'minutes' => 20], $token)->assertForbidden();
            $this->api('POST', '/pos/pin', ['user_id' => $cashier, 'pin' => '1001'], $token)->assertUnprocessable();
        }
        $this->api('GET', '/pos/orders', [], $token)->assertOk()->assertJsonCount(0);
        // Someone in the kitchen cannot sell, whatever the app says.
        $this->api('POST', '/pos/orders', $this->sale($token, $shift, ['cashier_id' => $this->makeUser(UserRole::Kitchen, $this->shop)->id]), $token)->assertForbidden();
        $this->assertSame(0, Order::count());
    }

    /** @return array{int, int, int} an order, a shift and a cashier */
    private function foreignRecords(Shop $shop, User $user): array
    {
        $till = Till::create(['shop_id' => $shop->id, 'name' => 'M', 'code' => 'T1']);
        $shift = Shift::create(['shop_id' => $shop->id, 'till_id' => $till->id, 'opened_by' => $user->id, 'opened_at' => now(), 'opening_cash' => '0']);
        $cashier = $this->makeUser(UserRole::Cashier, $shop);
        $cashier->setPin('1001');
        $cashier->save();

        return [$this->makeOrder($shop, [])->id, $shift->id, $cashier->id];
    }

    public function test_a_device_cannot_speak_for_another_one(): void
    {
        $token = $this->linked();
        $shift = $this->openShift($token);
        $second = Till::create(['name' => 'Back', 'code' => 'T2'])->refresh();
        $other = $this->linked('33333333-3333-4333-8333-333333333333', $second);
        $sale = $this->sale($other, $shift, ['device_id' => self::DEVICE]);
        $this->api('POST', '/pos/orders', $sale, $other)->assertConflict()->assertJsonPath('reason', 'till_taken');
        $this->api('POST', '/pos/shifts', ['till_id' => $this->till->id, 'device_id' => self::DEVICE, 'cashier_id' => $this->cashier->id, 'opening_cash' => 0], $other)->assertConflict();
    }

    public function test_access_ends_when_the_device_or_its_manager_is_removed(): void
    {
        $refused = fn (string $token, int $status, string $reason) => $this->api('GET', '/pos/bundle', [], $token)->assertStatus($status)->assertJsonPath('reason', $reason);
        $this->api('GET', '/pos/bundle')->assertUnauthorized()->assertJsonPath('reason', 'signed_out');
        $refused('made-up', 401, 'signed_out');

        // A Shop Admin unlinks the till on the website.
        $token = $this->linked();
        $this->api('GET', '/pos/bundle', [], $token)->assertOk();
        $this->actingAs($this->admin, 'web');
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        Volt::test('shop.settings')->assertSee('Counter tablet')->assertSee('Fryline POS 1.0.0')->call('unlink', $this->till->id)->assertDontSee('Counter tablet');
        $refused($token, 401, 'signed_out');

        // Signing in again replaces the old token.
        $old = $this->linked();
        $token = $this->linked();
        $refused($old, 401, 'signed_out');

        // The manager who signed it in loses the shop, the role or the account.
        $this->admin->shops()->detach();
        $refused($token, 403, 'no_access');
        $this->admin->assignToShop($this->shop);
        $this->api('GET', '/pos/bundle', [], $token)->assertOk();
        $this->admin->role = UserRole::Kitchen;
        $this->admin->save();
        $refused($token, 403, 'no_access');
        $this->admin->role = UserRole::ShopAdmin;
        $this->admin->is_active = false;
        $this->admin->save();
        $refused($token, 403, 'no_access');
        $this->admin->update(['is_active' => true]);
        $this->shop->update(['is_active' => false]);
        $refused($token, 403, 'no_access');
        $this->shop->update(['is_active' => true]);
        $this->tenant->update(['is_active' => false]);
        $refused($token, 403, 'suspended');
        $this->tenant->update(['is_active' => true]);

        // A token of another app.
        Device::signedIn()->update(['app' => 'kitchen']);
        $refused($token, 403, 'wrong_app');
        Device::signedIn()->update(['app' => 'pos']);

        $this->api('POST', '/logout', [], $token)->assertOk();
        $this->assertNull($this->till->refresh()->device_id);
        $refused($token, 401, 'signed_out');
        $this->api('GET', '/pos/nothing', [], $token)->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_a_sign_in_without_a_shop_expires(): void
    {
        $token = $this->login()->json('token');
        $this->travel(61)->minutes();
        $this->api('GET', '/pos/shops', [], $token)->assertUnauthorized();
        $token = $this->linked();
        $this->travel(90)->days();
        $this->api('GET', '/pos/bundle', [], $token)->assertOk();
    }

    public function test_the_token_does_not_open_the_website(): void
    {
        $token = $this->linked();
        app('auth')->forgetGuards();
        $this->getJson("/grill-house/shops/{$this->shop->id}/pos/bundle", ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->context()->set($this->tenant, $this->shop);
        // Nor does a website login open the API.
        $this->actingAs($this->admin, 'web')->getJson('/api/v1/pos/bundle')->assertUnauthorized();
    }

    public function test_the_api_also_answers_on_a_brand_domain(): void
    {
        $this->tenant->update(['domain' => 'grill.example', 'domain_live' => true]);
        $token = $this->linked();
        $this->context()->clear();
        $this->getJson('http://grill.example/api/v1/pos/bundle', ['Authorization' => "Bearer {$token}"])->assertOk()->assertJsonPath('brand.slug', 'grill-house');
    }

    public function test_online_orders_are_accepted_and_rejected_from_the_app(): void
    {
        $token = $this->linked();
        [$first, $second] = [$this->order(), $this->order()];
        $waiting = $this->api('GET', '/pos/online-orders', [], $token)->assertOk()->json();
        $this->assertSame([[$first->id, 'Pickup', null], [$second->id, 'Pickup', null]], array_map(fn ($row) => [$row['id'], $row['service'], $row['shop']], $waiting));

        $this->api('POST', "/pos/online-orders/{$first->id}/accept", ['cashier_id' => $this->cashier->id, 'minutes' => 25], $token)->assertOk()->assertJsonPath('message', 'Accepted as W-0001. The kitchen has it.');
        $this->assertSame([OnlineOrderState::Accepted, $this->cashier->id], [$first->refresh()->state, $first->order->created_by]);
        $this->api('POST', "/pos/online-orders/{$second->id}/reject", ['cashier_id' => $this->cashier->id, 'reason' => 'Too busy'], $token)->assertOk();
        $this->api('POST', "/pos/online-orders/{$second->id}/reject", ['cashier_id' => $this->cashier->id, 'reason' => 'Too busy'], $token)->assertConflict();
        $this->assertSame(OnlineOrderState::Rejected, $second->refresh()->state);

        $this->shop->update(['auto_accept' => true]);
        $third = $this->order();
        $this->api('GET', '/pos/online-orders', [], $token)->assertJsonCount(1)->assertJsonPath('0.number', 'W-0002');
        $this->api('POST', "/pos/online-orders/{$third->id}/seen", [], $token)->assertOk();
        $this->api('GET', '/pos/online-orders', [], $token)->assertJsonCount(0);
    }

    private function order(): OnlineOrder
    {
        $this->context()->set($this->tenant);
        URL::defaults(['tenant_slug' => 'grill-house']);
        $this->choose();
        $token = $this->send($this->basket())->assertOk()->json('token');
        $this->context()->set($this->tenant, $this->shop);

        return OnlineOrder::where('token', $token)->sole();
    }
}
