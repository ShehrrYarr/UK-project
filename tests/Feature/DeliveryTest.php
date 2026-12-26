<?php

namespace Tests\Feature;

use App\Couriers\SimulatedCourier;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Mail\OrderUpdate;
use App\Models\Integration;
use App\Models\OnlineOrder;
use App\Services\DeliveryService;
use App\Support\Phone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->withoutDefer(); // messages go out straight away
        Mail::fake();
    }

    private function deliveries(): DeliveryService
    {
        return app(DeliveryService::class);
    }

    /** @return list<string> subjects in the order they were sent */
    private function subjects(): array
    {
        return Mail::sent(OrderUpdate::class)->map(fn (OrderUpdate $mail) => $mail->envelope()->subject)->all();
    }

    public function test_own_driver_delivers_an_order(): void
    {
        $driver = $this->makeUser(UserRole::Driver, $this->shop, ['name' => 'Dana Rider']);
        $other = $this->makeUser(UserRole::Driver, $this->shop);
        $online = $this->acceptedDelivery(tip: 150);
        $this->deliveries()->assign($online, $driver);

        $base = "/grill-house/shops/{$this->shop->id}";
        $this->actingAs($other)->get("{$base}/deliveries")->assertOk()->assertDontSee('1 High Street');
        $this->actingAs($driver)->get('/grill-house/home')->assertRedirect($base);
        $this->get($base)->assertRedirect("{$base}/deliveries");
        $this->get("{$base}/deliveries")->assertOk()->assertSee('1 High Street')->assertSee('Still cooking')->assertSee('Already paid');
        foreach (['kitchen', 'pos', 'online-orders', 'orders', 'dashboard'] as $page) {
            $this->get("{$base}/{$page}")->assertForbidden();
        }
        $this->actingAs($this->admin)->get("{$base}/deliveries")->assertForbidden();

        $online->order->update(['status' => OrderStatus::Ready]);
        $this->context()->set($this->tenant, $this->shop);
        $this->actingAs($driver);
        $page = Volt::test('shop.deliveries')->assertSee('Ready to take')->call('leave', $online->id)->assertSee('On its way');
        $this->assertSame(OrderStatus::Completed, $online->order->refresh()->status);
        $this->context()->set($this->tenant);
        $this->get("/grill-house/order/{$online->token}")->assertSee('On its way')->assertSee('Dana has your food')->assertDontSee('Dana Rider');
        $this->context()->set($this->tenant, $this->shop);
        $page->call('deliver', $online->id)->assertSee('1 delivered today')->assertSee('£1.50 in tips');
        $this->assertNotNull($online->refresh()->delivered_at);
        $this->context()->set($this->tenant);
        $this->get("/grill-house/order/{$online->token}")->assertSee('Delivered');

        $this->expectException(PosException::class);
        $this->deliveries()->deliver($online);
    }

    public function test_only_this_shops_drivers_can_be_given_an_order_and_only_theirs_can_be_moved(): void
    {
        $online = $this->acceptedDelivery();
        $elsewhere = $this->makeUser(UserRole::Driver, $this->makeShop('MAN'));
        foreach ([$elsewhere, $this->admin] as $wrong) {
            try {
                $this->deliveries()->assign($online, $wrong);
                $this->fail('Assigned to someone who cannot deliver for this shop.');
            } catch (PosException $e) {
                $this->assertSame('driver_invalid', $e->reason);
            }
        }
        $this->actingAs($this->makeUser(UserRole::Driver, $this->shop));
        $this->context()->set($this->tenant, $this->shop);
        try {
            Volt::test('shop.deliveries')->call('deliver', $online->id);
            $this->fail('A driver moved someone else\'s order.');
        } catch (ModelNotFoundException) {
            $this->assertNull($online->refresh()->delivered_at);
        }
    }

    public function test_customer_hears_about_each_stage_once(): void
    {
        $online = $this->acceptedDelivery();
        $order = $online->order;
        foreach ([OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Completed, OrderStatus::Ready, OrderStatus::Completed] as $status) {
            $order->update(['status' => $status]);
        }
        $this->deliveries()->deliver($online);
        $this->assertSame(['Order sent', 'Order confirmed (W-0001)', 'On its way (W-0001)'], $this->subjects());
        $mail = Mail::sent(OrderUpdate::class)->last();
        $this->assertTrue($mail->hasTo('sam@example.com'));
        $html = $mail->render();
        $this->assertStringContainsString("/grill-house/order/{$online->token}", $html);
        $this->assertStringContainsString('£13.50', $html);
        $mail->assertSeeInText('2 x Burger');

        $this->choose();
        $collection = OnlineOrder::where('token', $this->send($this->basket())->json('token'))->sole();
        $this->service()->accept($collection, $this->admin)->order->update(['status' => OrderStatus::Ready]);
        $rejected = OnlineOrder::where('token', $this->send($this->basket())->json('token'))->sole();
        $this->service()->reject($rejected, 'Sorry, we are closing early today');
        $this->assertSame(['Order sent', 'Order confirmed (W-0002)', 'Ready to collect (W-0002)', 'Order sent', 'Order cancelled'], array_slice($this->subjects(), 3));
        $this->assertStringContainsString('closing early', Mail::sent(OrderUpdate::class)->last()->render());

        // Never paid, so never an order.
        $this->choose('delivery');
        $this->send($this->delivery());
        $this->travel(31)->minutes();
        $this->artisan('online:tend');
        $this->assertCount(8, $this->subjects());
    }

    public function test_texts_use_the_brands_own_twilio_and_a_failure_changes_nothing(): void
    {
        $sid = 'AC'.str_repeat('a', 32);
        Integration::create(['provider' => 'twilio', 'credentials' => ['account_sid' => $sid, 'auth_token' => str_repeat('b', 32), 'from' => 'Grill House']]);
        Http::fake(['api.twilio.com/*' => Http::sequence()->push(['sid' => 'SM1'], 201)->push(['message' => 'No credit'], 400)]);
        $online = $this->acceptedDelivery();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), "/Accounts/{$sid}/Messages.json") && $request['To'] === '+447700900123' && str_contains($request['Body'], 'Order confirmed') && str_contains($request['Body'], $online->token));
        $this->deliveries()->leave($online);
        $this->assertSame(OrderStatus::Completed, $online->order->refresh()->status);
        $this->assertContains('On its way (W-0001)', $this->subjects());
    }

    public function test_phone_numbers(): void
    {
        foreach (['07700 900123' => '+447700900123', '+44 (0)7700 900123' => '+447700900123', '0044 7700 900123' => '+447700900123', '+33 6 12 34 56 78' => '+33612345678', '12345' => null, '' => null] as $input => $expected) {
            $this->assertSame($expected, Phone::international((string) $input), (string) $input);
        }
        $this->assertNull(Phone::mobile('020 7946 0101'));
    }

    public function test_test_courier_from_the_board(): void
    {
        $online = $this->acceptedDelivery();
        $this->actingAs($this->admin);
        $this->context()->set($this->tenant, $this->shop);
        $board = Volt::test('shop.online-orders')->assertSee('Test courier')->call('quoteCourier', $online->id)->assertSee('£5.95')->call('bookCourier')->assertSee('finding a courier');
        $this->assertSame(['simulated', 'pending', '5.95'], [$online->refresh()->courier, $online->courier_status, $online->courier_fee]);
        $board->call('assign', $online->id, (string) $this->makeUser(UserRole::Driver, $this->shop)->id)->assertDispatched('toast', type: 'error');
        $board->call('cancelCourier', $online->id);
        $this->assertSame([null, null, 1], [$online->refresh()->courier, $online->courier_ref, $online->courier_tries]);

        $board->call('quoteCourier', $online->id)->call('bookCourier');
        foreach (['pickup', 'pickup_complete', 'dropoff', 'delivered'] as $status) {
            $this->travel(2)->minutes();
            $board->call('check');
            $this->assertSame($status, $online->refresh()->courier_status);
        }
        $this->assertNotNull($online->delivered_at);
        $this->context()->set($this->tenant);
    }

    public function test_courier_needs_an_order_that_is_already_paid(): void
    {
        $this->shop->update(['pay_on_delivery' => true]);
        $this->choose('delivery');
        $online = OnlineOrder::where('token', $this->send($this->delivery(['payment' => 'in_person']))->assertOk()->json('token'))->sole();
        $online = $this->service()->accept($online, $this->admin);
        $driver = $this->makeUser(UserRole::Driver, $this->shop);
        $this->deliveries()->assign($online, $driver);
        $this->actingAs($driver)->get("/grill-house/shops/{$this->shop->id}/deliveries")->assertSee('Collect £13.50');
        $this->expectExceptionMessage('A courier cannot take payment');
        $this->deliveries()->quote($online);
    }

    public function test_courier_is_cancelled_with_the_order(): void
    {
        $online = $this->acceptedDelivery();
        $online = $this->deliveries()->book($online, 'q');
        $ref = $online->courier_ref;
        $online->order->update(['status' => OrderStatus::Cancelled]);
        $this->travel(2)->minutes();
        $this->artisan('online:tend')->assertSuccessful();
        $this->assertNull($online->refresh()->courier);
        $this->assertSame('canceled', app(SimulatedCourier::class)->find($ref)['status']);
    }

    // ---- Uber Direct ----

    private function connectUber(): void
    {
        Integration::create(['provider' => 'uber', 'credentials' => ['customer_id' => 'cust-0001-0002', 'client_id' => 'client-000001', 'client_secret' => 'uber-hidden-secret', 'signing_key' => 'signing']]);
    }

    private function uberSays(array $data, string $key = 'signing'): TestResponse
    {
        $body = json_encode(['kind' => 'event.delivery_status', 'status' => $data['status'], 'data' => $data]);

        return $this->call('POST', '/grill-house/uber/webhook', server: ['HTTP_X_UBER_SIGNATURE' => hash_hmac('sha256', $body, $key), 'CONTENT_TYPE' => 'application/json'], content: $body);
    }

    public function test_uber_direct_from_quote_to_delivered(): void
    {
        $this->connectUber();
        $online = $this->acceptedDelivery(tip: 200);
        $answers = ['down', 'ok'];
        $keys = [];
        Http::fake(function (Request $request) use (&$answers, &$keys) {
            if (str_contains($request->url(), 'auth.uber.com')) {
                return Http::response(['access_token' => 'token-1', 'expires_in' => 2592000]);
            }
            if (str_ends_with($request->url(), '/delivery_quotes')) {
                return Http::response(['id' => 'dqt_1', 'fee' => 620, 'currency' => 'gbp', 'duration' => 30]);
            }
            if (str_ends_with($request->url(), '/deliveries')) {
                $keys[] = $request['idempotency_key'];
                if (array_shift($answers) === 'down') {
                    throw new ConnectionException('timeout');
                }

                return Http::response(['id' => 'del_1', 'status' => 'pending', 'fee' => 620, 'tracking_url' => 'https://www.ubereats.com/orders/1', 'courier' => null]);
            }

            return null;
        });

        $quote = $this->deliveries()->quote($online);
        $this->assertSame([620, 30, 'Uber Direct'], [$quote['fee'], $quote['minutes'], $quote['name']]);
        try {
            $this->deliveries()->book($online, 'dqt_1');
            $this->fail('No answer from Uber went unnoticed.');
        } catch (PosException $e) {
            $this->assertStringContainsString('may still have been booked', $e->getMessage());
        }
        $online = $this->deliveries()->book($online, 'dqt_1');
        $this->assertSame($keys[0], $keys[1], 'The second try repeats the first booking instead of making another.');
        $this->assertSame(['uber', 'pending', 'del_1', '6.20'], [$online->courier, $online->courier_status, $online->courier_ref, $online->courier_fee]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'customers/cust-0001-0002/deliveries') && $request['quote_id'] === 'dqt_1' && $request['tip'] === 200
            && $request['pickup_address'] === '45 High Street, London, NW1 8AB, United Kingdom' && $request['pickup_phone_number'] === '+442079460101' && $request['dropoff_address'] === '1 High Street, London, NW1 8AB, United Kingdom'
            && $request['dropoff_phone_number'] === '+447700900123' && $request->hasHeader('Authorization', 'Bearer token-1'));
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), 'auth.uber.com')), 'The token is reused.');
        $this->assertStringNotContainsString('token-1', (string) DB::table('cache')->pluck('value')->join(''));
        try {
            $this->deliveries()->book($online, 'dqt_1');
            $this->fail('Booked twice.');
        } catch (PosException $e) {
            $this->assertSame('courier_booked', $e->reason);
        }

        $courier = ['name' => 'Alex Courier', 'phone_number' => '+447700900999'];
        $this->uberSays(['id' => 'del_1', 'status' => 'delivered'], 'wrong')->assertStatus(400);
        $this->assertNull($online->refresh()->delivered_at);
        $this->uberSays(['id' => 'del_1', 'status' => 'dropoff', 'courier' => $courier, 'tracking_url' => 'https://www.ubereats.com/orders/1'])->assertOk();
        $this->uberSays(['id' => 'del_1', 'status' => 'pickup'])->assertOk();
        $this->assertSame('dropoff', $online->refresh()->courier_status, 'A late message does not move it back.');
        $this->get("/grill-house/order/{$online->token}")->assertSee('Alex has your food')->assertSee('https://www.ubereats.com/orders/1');
        $this->uberSays(['id' => 'del_1', 'status' => 'delivered'])->assertOk();
        $this->assertNotNull($online->refresh()->delivered_at);
    }

    public function test_uber_cancelling_lets_staff_book_again(): void
    {
        $this->connectUber();
        $online = $this->acceptedDelivery();
        $online->update(['courier' => 'uber', 'courier_ref' => 'del_9', 'courier_status' => 'pickup']);
        $this->uberSays(['id' => 'del_9', 'status' => 'canceled'])->assertOk();
        $this->assertSame([null, null, 1], [$online->refresh()->courier, $online->courier_ref, $online->courier_tries]);
        $this->assertStringContainsString('courier cancelled', $online->courier_problem);
        $this->uberSays(['id' => 'del_9', 'status' => 'delivered'])->assertOk();
        $this->assertNull($online->refresh()->delivered_at, 'The old booking no longer counts.');
    }

    public function test_owner_connects_uber_and_twilio(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        Http::fake([
            'auth.uber.com/*' => Http::sequence()->push(['error' => 'invalid_client'], 401)->push(['access_token' => 't', 'expires_in' => 3600]),
            'api.uber.com/*' => Http::response(['data' => []]), 'api.twilio.com/*' => Http::response(['status' => 'active']),
        ]);
        $keys = ['customer_id' => 'cust-0001-0002', 'client_id' => 'client-000001', 'client_secret' => 'uber-hidden-secret', 'signing_key' => ''];
        $page = Volt::test('tenant.connections')->set('uber', $keys)->call('save', 'uber')->assertHasErrors('uber.customer_id');
        $this->assertSame(0, Integration::count());
        $page->call('save', 'uber')->assertHasNoErrors()->assertDontSee('uber-hidden-secret');
        $this->assertStringNotContainsString('hidden', DB::table('integrations')->value('credentials'));
        $page->set('twilio', ['account_sid' => 'nope', 'auth_token' => 'x', 'from' => 'A name far too long'])->call('save', 'twilio')->assertHasErrors(['twilio.account_sid', 'twilio.auth_token', 'twilio.from']);
        $page->set('twilio', ['account_sid' => 'AC'.str_repeat('1', 32), 'auth_token' => str_repeat('2', 32), 'from' => 'Grill House'])->call('save', 'twilio')->assertHasNoErrors();
        $this->assertSame(2, Integration::count());
        $page->call('toggle', 'uber');
        $this->assertNull(Integration::active('uber'));
    }
}
