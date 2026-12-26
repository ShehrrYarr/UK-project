<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\DeliveryArea;
use App\Models\Ingredient;
use App\Models\Integration;
use App\Models\MenuItem;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\ShopStock;
use App\Models\Storefront;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Payments\SimulatedGateway;
use App\Services\OnlineOrderService;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class OnlineOrderTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private MenuItem $burger;

    private Ingredient $beef;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->tenant = $this->makeTenant('grill-house');
        $this->context()->set($this->tenant);
        TaxRate::create(['name' => 'Standard', 'rate' => '20', 'is_default' => true]);
        $this->shop = $this->makeShop('CAM', ['online_enabled' => true, 'collection_enabled' => true, 'delivery_enabled' => true, 'pay_on_collection' => true, 'pay_on_delivery' => false,
            'auto_accept' => false, 'accept_minutes' => 5, 'latitude' => 51.5413, 'longitude' => -0.1434]);
        DeliveryArea::create(['shop_id' => $this->shop->id, 'type' => 'distance', 'max_miles' => '3', 'fee' => '2.50', 'min_order' => '10.00']);
        foreach (['collection', 'delivery'] as $service) {
            foreach (range(1, 7) as $day) {
                ShopHours::create(['shop_id' => $this->shop->id, 'service' => $service, 'weekday' => $day, 'opens' => '00:00', 'closes' => '00:00']);
            }
        }
        $this->beef = $this->makeIngredient('Beef', Unit::Gram, '0.01');
        ShopStock::create(['shop_id' => $this->shop->id, 'ingredient_id' => $this->beef->id, 'quantity' => '1000']);
        $this->burger = $this->makeMenuItem($this->shop, 'Burger', [$this->beef->id => '100']);
        $this->admin = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        $storefront = Storefront::current();
        $storefront->update(['template' => 'bold', 'is_live' => true]);
        $storefront->publish();
        URL::defaults(['tenant_slug' => 'grill-house']);
        Http::preventStrayRequests();
        Http::fake(['*/postcodes/NW1%208AB' => Http::response(['result' => ['latitude' => 51.5413, 'longitude' => -0.1434]])]);
    }

    private function choose(string $service = 'collection'): void
    {
        $this->postJson('/grill-house/choose-shop-online', ['shop_id' => $this->shop->id, 'service' => $service, 'postcode' => 'NW1 8AB'])->assertOk();
    }

    /** @return array<string, mixed> two burgers at £5.50 */
    private function basket(array $changes = []): array
    {
        return $changes + ['uuid' => (string) Str::uuid(), 'shop_id' => $this->shop->id, 'service' => 'collection', 'payment' => 'in_person', 'total' => 1100, 'tip' => 0,
            'name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'items' => [['item_id' => $this->burger->id, 'quantity' => 2, 'modifiers' => [], 'choices' => []]]];
    }

    private function delivery(array $changes = []): array
    {
        return $this->basket($changes + ['service' => 'delivery', 'payment' => 'card', 'total' => 1350, 'address_line1' => '1 High Street', 'town' => 'London']);
    }

    private function send(array $basket): TestResponse
    {
        return $this->postJson('/grill-house/checkout', $basket);
    }

    private function paidDelivery(int $tip = 0): OnlineOrder
    {
        $this->choose('delivery');
        $token = $this->send($this->delivery(['tip' => $tip]))->assertOk()->json('token');
        $this->postJson("/grill-house/order/{$token}/test-payment")->assertOk();

        return OnlineOrder::where('token', $token)->sole();
    }

    private function service(): OnlineOrderService
    {
        return app(OnlineOrderService::class);
    }

    private function shift(): Shift
    {
        $till = Till::create(['shop_id' => $this->shop->id, 'name' => 'Till 1', 'code' => 'T1', 'is_active' => true]);

        return app(ShiftService::class)->open($till, $this->admin, '50.00');
    }

    public function test_collection_order_is_paid_at_the_till(): void
    {
        $this->get('/grill-house/checkout')->assertRedirect('/grill-house/menu');
        $this->choose();
        $this->get('/grill-house/checkout')->assertOk()->assertSee('Your details')->assertHeader('Referrer-Policy', 'same-origin');

        $token = $this->send($this->basket(['notes' => 'No ketchup']))->assertOk()->assertJson(['secret' => null])->json('token');
        $online = OnlineOrder::where('token', $token)->sole();
        $this->assertSame(OnlineOrderState::Placed, $online->state);
        $this->assertSame(0, Order::count(), 'Nothing reaches the kitchen before the shop accepts.');
        $this->get("/grill-house/order/{$token}")->assertOk()->assertSee('Order sent')->assertSee('Pay when you collect');
        $before = $this->getJson("/grill-house/order/{$token}/status")->json('key');

        $online = $this->service()->accept($online, $this->admin, 25);
        $order = $online->order;
        $this->assertSame(['W-0001', '11.00', '9.17', '1.83', 'unpaid', 'pending', 'No ketchup'], [$order->order_no, $order->total_amount, $order->net_amount, $order->vat_amount, $order->payment_status->value, $order->status->value, $order->kitchen_notes]);
        $this->assertSame('800.0000', ShopStock::where('ingredient_id', $this->beef->id)->value('quantity'));
        $this->assertEqualsWithDelta(25, now()->diffInMinutes($online->due_at), 1);
        $this->assertNotSame($before, $this->getJson("/grill-house/order/{$token}/status")->json('key'));
        $this->get("/grill-house/order/{$token}")->assertSee('Order confirmed')->assertSee('W-0001');
        $this->get('/grill-house')->assertSee('Follow your order');

        $shift = $this->shift();
        app(OrderService::class)->pay($order, $shift, [['method' => 'cash', 'amount' => 1100, 'tendered' => 2000]], $this->admin);
        $this->assertSame([PaymentStatus::Paid, $shift->id], [$order->refresh()->payment_status, $order->shift_id]);

        $this->expectException(PosException::class);
        $this->service()->accept($online, $this->admin);
    }

    public function test_card_is_reserved_then_charged_on_acceptance_and_refunded_in_full(): void
    {
        $online = $this->paidDelivery(tip: 200);
        $gateway = app(SimulatedGateway::class);
        $this->assertSame([OnlineOrderState::Placed, 'authorised', '13.50', '2.00', '2.50'], [$online->state, $online->payment_state, $online->total_amount, $online->tip_amount, $online->delivery_fee]);
        $this->assertSame(['authorised', 1550], [$gateway->read($online->payment_ref)['state'], $gateway->read($online->payment_ref)['amount']]);

        $online = $this->service()->accept($online, $this->admin);
        $this->service()->settle($online);
        $this->service()->settle($online);
        $this->assertSame('captured', $gateway->read($online->payment_ref)['state']);
        $payment = Payment::sole();
        $this->assertSame(['online', '13.50', null], [$payment->method->value, $payment->amount, $payment->shift_id], 'The tip is not part of the sale.');
        $this->assertSame(PaymentStatus::Paid, $online->order->refresh()->payment_status);
        $this->assertSame('delivery', $online->order->order_source->value);
        $this->assertSame(['Delivery', '2.50'], [$online->order->fees->sole()->name, $online->order->fees->sole()->total_amount]);

        $shift = $this->shift();
        $line = $online->order->items->sole();
        $refunds = app(RefundService::class);
        $first = $refunds->refund($online->order, $shift, [$line->id => 1], 'cash', 'Cold', true, $this->admin, $this->admin);
        $this->assertSame(['online', '5.50'], [$first->method->value, $first->amount]);
        $refunds->refund($online->order, $shift, [$line->id => 1], 'cash', 'Cold', true, $this->admin, $this->admin);
        $this->assertSame([550, 1000], array_values($gateway->read($online->payment_ref)['refunds']), 'The rest includes the delivery fee and the tip.');
        $this->assertSame('50.00', app(ShiftService::class)->expectedCash($shift), 'No cash leaves the drawer.');
        $this->get("/grill-house/order/{$online->token}")->assertSee('Order cancelled');
    }

    public function test_rejected_or_ignored_orders_release_the_card(): void
    {
        $gateway = app(SimulatedGateway::class);
        $rejected = $this->paidDelivery();
        $this->service()->reject($rejected, 'Sorry, too busy');
        $this->assertSame('released', $gateway->read($rejected->payment_ref)['state']);
        $this->get("/grill-house/order/{$rejected->token}")->assertSee('Sorry, too busy')->assertSee('You have not been charged');

        $ignored = $this->paidDelivery();
        $unpaid = $this->send($this->delivery())->json('token');
        $this->travel(4)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertSame(OnlineOrderState::Placed, $ignored->refresh()->state);
        $this->travel(2)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertSame([OnlineOrderState::Expired, 'released'], [$ignored->refresh()->state, $ignored->payment_state]);
        $this->assertSame('awaiting_payment', OnlineOrder::where('token', $unpaid)->sole()->state->value);
        $this->travel(30)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertSame(['expired', 'released'], [OnlineOrder::where('token', $unpaid)->sole()->state->value, OnlineOrder::where('token', $unpaid)->sole()->payment_state]);
        $this->assertSame([0, 0], [Order::count(), Payment::count()]);
    }

    public function test_scheduler_finds_a_payment_whose_customer_left(): void
    {
        $this->choose('delivery');
        $online = OnlineOrder::where('token', $this->send($this->delivery())->json('token'))->sole();
        app(SimulatedGateway::class)->authorise($online->payment_ref);
        $this->travel(2)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertSame(OnlineOrderState::Placed, $online->refresh()->state);
    }

    public function test_checkout_refuses_what_it_should(): void
    {
        $this->send($this->basket())->assertStatus(409)->assertJson(['reason' => 'shop_changed']);
        $this->choose();
        $this->send($this->basket(['total' => 1]))->assertStatus(409)->assertJson(['reason' => 'menu_changed']);
        $this->send($this->basket(['phone' => 'call me', 'email' => 'nope']))->assertStatus(422)->assertJsonValidationErrors(['phone', 'email']);
        $this->send($this->basket(['items' => [['item_id' => $this->burger->id, 'quantity' => -2]]]))->assertStatus(422);

        $basket = $this->basket();
        $token = $this->send($basket)->assertOk()->json('token');
        $this->assertSame($token, $this->send($basket)->assertOk()->json('token'), 'Sending twice orders once.');
        $this->send(['name' => 'Someone else'] + $basket)->assertStatus(409)->assertJson(['reason' => 'already_sent']);
        $this->assertSame(1, OnlineOrder::count());

        $this->choose('delivery');
        $this->send($this->delivery(['payment' => 'in_person']))->assertStatus(422)->assertJson(['reason' => 'payment_method']);
        $this->send($this->delivery(['address_line1' => '']))->assertJsonValidationErrors('address_line1');
        $one = [['item_id' => $this->burger->id, 'quantity' => 1]];
        $this->send($this->delivery(['items' => $one, 'total' => 800]))->assertStatus(422)->assertJson(['reason' => 'below_minimum']);

        $this->burger->update(['is_online' => false]);
        $this->choose();
        $this->send($this->basket())->assertStatus(409)->assertJson(['reason' => 'menu_changed']);
        $this->burger->update(['is_online' => true]);
        $this->shop->update(['block_out_of_stock' => true]);
        ShopStock::query()->update(['quantity' => '10']);
        $this->send($this->basket())->assertStatus(409)->assertSee('sold out');
        $this->shop->update(['online_paused_until' => now()->addHour()]);
        $this->send($this->basket())->assertStatus(409)->assertJson(['reason' => 'closed']);
        $this->assertSame(1, OnlineOrder::count());
    }

    public function test_shop_can_accept_automatically(): void
    {
        $this->shop->update(['auto_accept' => true]);
        $this->choose();
        $token = $this->send($this->basket())->json('token');
        $this->assertSame(OnlineOrderState::Accepted, OnlineOrder::where('token', $token)->sole()->state);
        $this->assertNull(Order::sole()->created_by);

        // Without the ingredients a person has to decide.
        $this->shop->update(['block_out_of_stock' => true]);
        $online = $this->paidDelivery();
        $this->assertSame(OnlineOrderState::Accepted, $online->state);
        ShopStock::query()->update(['quantity' => '0']);
        $this->assertSame(2, Order::count());
    }

    public function test_board_and_kitchen(): void
    {
        $online = $this->paidDelivery();
        $url = "/grill-house/shops/{$this->shop->id}/online-orders";
        $this->actingAs($this->makeUser(UserRole::Kitchen, $this->shop))->get($url)->assertForbidden();
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Sam Example')->assertSee('1 High Street');
        $this->getJson("/grill-house/shops/{$this->shop->id}/pos/online")->assertExactJson(['count' => 1, 'latest' => $online->id]);

        $this->context()->set($this->tenant, $this->shop);
        $board = Volt::test('shop.online-orders')->set("minutes.{$online->id}", 30)->call('accept', $online->id)->assertDispatched('toast');
        $this->assertSame([OnlineOrderState::Accepted, $this->admin->id], [$online->refresh()->state, $online->order->created_by]);
        $board->assertSee('W-0001')->call('accept', $online->id)->assertDispatched('toast', type: 'error');
        Volt::test('shop.kitchen')->assertSee('W-0001')->assertSee('Delivery')->assertSee('Sam Example');
        $receipt = Volt::test('shop.orders')->call('receipt', $online->order_id);
        $this->assertStringContainsString('1 High Street, London, NW1 8AB', json_encode($receipt->effects['returns'] ?? []));
        $this->context()->set($this->tenant);
    }

    public function test_one_brand_never_sees_another_brands_order(): void
    {
        $online = $this->paidDelivery();
        $other = $this->makeTenant('other-brand');
        $this->context()->runAs($other, function () {
            Storefront::current()->update(['is_live' => true]);
            Storefront::current()->publish();
        });
        $this->get("/other-brand/order/{$online->token}")->assertNotFound();
        $this->getJson("/other-brand/order/{$online->token}/status")->assertNotFound();
        $this->get('/grill-house/order/'.str_repeat('a', 40))->assertNotFound();
    }

    // ---- Stripe ----

    private function connectStripe(): void
    {
        Integration::create(['provider' => 'stripe', 'credentials' => ['public_key' => 'pk_test_abc', 'secret_key' => 'sk_test_topsecret', 'webhook_secret' => 'whsec_abc']]);
    }

    private function webhook(string $ref, string $secret = 'whsec_abc', ?int $time = null): TestResponse
    {
        $body = json_encode(['type' => 'payment_intent.amount_capturable_updated', 'data' => ['object' => ['id' => $ref]]]);
        $time ??= now()->getTimestamp();

        return $this->call('POST', '/grill-house/stripe/webhook', server: ['HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret), 'CONTENT_TYPE' => 'application/json'], content: $body);
    }

    public function test_stripe_payment_from_checkout_to_capture(): void
    {
        $this->connectStripe();
        $intent = ['id' => 'pi_1', 'client_secret' => 'pi_1_secret_x', 'amount' => 1350, 'status' => 'requires_payment_method'];
        $captures = 0;
        Http::fake(function (Request $request) use (&$intent, &$captures) {
            if (! str_starts_with($request->url(), 'https://api.stripe.com/v1/payment_intents')) {
                return null;
            }
            if (str_ends_with($request->url(), '/capture')) {
                return ++$captures === 1 ? Http::response(['error' => ['message' => 'Try again']], 500) : Http::response(['status' => 'succeeded'] + $intent);
            }

            return Http::response($intent);
        });
        $this->choose('delivery');
        $this->get('/grill-house/checkout')->assertSee('pk_test_abc')->assertDontSee('sk_test_topsecret');
        $online = OnlineOrder::where('token', $this->send($this->delivery())->assertOk()->assertJson(['secret' => 'pi_1_secret_x'])->json('token'))->sole();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['amount'] === 1350 && $request['capture_method'] === 'manual' && $request->hasHeader('Idempotency-Key') && $request->hasHeader('Authorization', 'Bearer sk_test_topsecret'));
        $this->postJson("/grill-house/order/{$online->token}/test-payment")->assertNotFound();

        $this->webhook('pi_1', 'whsec_wrong')->assertStatus(400);
        $this->webhook('pi_1', time: now()->subHour()->getTimestamp())->assertStatus(400);
        $this->webhook('pi_1')->assertOk();
        $this->assertSame(OnlineOrderState::AwaitingPayment, $online->refresh()->state, 'The webhook alone does not prove a payment.');
        $intent = ['status' => 'requires_capture', 'amount' => 100] + $intent;
        $this->webhook('pi_1')->assertOk();
        $this->assertSame(OnlineOrderState::AwaitingPayment, $online->refresh()->state, 'A smaller payment does not count.');
        $intent['amount'] = 1350;
        $this->webhook('pi_1')->assertOk();
        $this->webhook('pi_1')->assertOk();
        $this->assertSame(OnlineOrderState::Placed, $online->refresh()->state);

        $online = $this->service()->accept($online, $this->admin);
        $this->assertSame(['authorised', 'Stripe: Try again', 'unpaid'], [$online->payment_state, $online->payment_error, $online->order->payment_status->value]);
        $this->travel(2)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertSame(['captured', null, 'paid'], [$online->refresh()->payment_state, $online->payment_error, $online->order->refresh()->payment_status->value]);
        $this->assertSame(1, Payment::count());
    }

    public function test_owner_connects_stripe_and_keys_stay_secret(): void
    {
        $owner = $this->makeUser(UserRole::SuperAdmin);
        $this->actingAs($this->admin)->get('/grill-house/settings')->assertForbidden();
        $this->actingAs($owner);
        $keys = ['public_key' => 'pk_test_abc1234', 'secret_key' => 'sk_test_hidden9876', 'webhook_secret' => ''];
        Http::fake(['api.stripe.com/*' => Http::sequence()->push(['error' => ['message' => 'Invalid API Key provided']], 401)->whenEmpty(Http::response(['data' => []]))]);

        $page = Volt::test('tenant.settings')->set('tab', 'payments')->set('stripe', $keys)->call('saveStripe')->assertHasErrors('stripe.secret_key');
        $this->assertSame(0, Integration::count());
        $page->set('stripe.public_key', 'pk_live_abc1234')->call('saveStripe')->assertHasErrors('stripe.secret_key');
        $page->set('stripe', $keys)->call('saveStripe')->assertHasNoErrors()->assertDontSee('sk_test_hidden9876')->assertSee('9876');
        $this->assertStringNotContainsString('hidden9876', DB::table('integrations')->value('credentials'));
        $page->call('toggleStripe');
        $this->assertNull(Integration::active('stripe'));
    }

    public function test_cancelled_order_with_a_failed_charge_gives_the_card_back(): void
    {
        $online = $this->paidDelivery();
        $online = $this->service()->accept($online, $this->admin);
        // As if taking the money had failed just now.
        Payment::query()->delete();
        $online->order->update(['payment_status' => PaymentStatus::Unpaid]);
        $online->update(['payment_state' => 'authorised']);
        $refunds = app(RefundService::class);
        try {
            $refunds->cancel($online->order, 'Changed mind', false, $this->admin);
            $this->fail('A payment that is still being taken must finish first.');
        } catch (PosException $e) {
            $this->assertSame('not_cancellable', $e->reason);
        }
        $online->update(['payment_error' => 'Stripe: declined']);
        $refunds->cancel($online->order, 'Changed mind', false, $this->admin);
        $this->assertSame(OrderStatus::Cancelled, $online->order->refresh()->status);
        $this->service()->settle($online);
        $this->assertSame('released', $online->refresh()->payment_state);
        $this->assertSame([1350], array_values(app(SimulatedGateway::class)->read($online->payment_ref)['refunds']), 'It had been captured after all, so it is refunded.');
    }
}
