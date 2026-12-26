<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\OnlineOrder;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\Shift;
use App\Models\Till;
use App\Services\DeliveryService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\ReportService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

class RewardsTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
    }

    private function promo(array $changes = []): PromoCode
    {
        return PromoCode::create($changes + ['code' => 'SAVE10', 'type' => 'percent', 'value' => '10', 'min_spend' => '5'])->refresh();
    }

    private function loyalty(array $changes = []): void
    {
        $this->tenant->update(['loyalty' => $changes + ['enabled' => true, 'per_pound' => 2, 'points' => 100, 'value' => '5.00', 'months' => 12]]);
    }

    private function member(int $points = 0): Customer
    {
        $this->post('/grill-house/account/register', ['name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'password' => 'burgers-please'])->assertSessionHasNoErrors();
        $customer = Customer::sole();
        if ($points) {
            LoyaltyEntry::create(['customer_id' => $customer->id, 'type' => 'earned', 'points' => $points, 'remaining' => $points, 'expires_at' => now()->addYear()]);
        }

        return $customer;
    }

    private function balance(Customer $customer): int
    {
        return app(LoyaltyService::class)->balance($customer);
    }

    private function order(array $basket): OnlineOrder
    {
        return OnlineOrder::where('token', $this->send($basket)->assertOk()->json('token'))->sole();
    }

    private function shift(): Shift
    {
        $till = Till::firstOrCreate(['shop_id' => $this->shop->id, 'code' => 'T1'], ['name' => 'Front till']);

        return app(ShiftService::class)->open($till, $this->admin, '100.00');
    }

    // ---- Promo codes ----

    public function test_promo_code_lowers_the_price_and_its_vat(): void
    {
        $this->promo();
        $this->choose();
        $this->postJson('/grill-house/checkout/promo', ['code' => ' save 10 '])->assertOk()->assertJson(['code' => 'SAVE10', 'type' => 'percent', 'value' => 1000, 'min_spend' => 500]);
        $this->postJson('/grill-house/checkout/promo', ['code' => 'NOPE'])->assertStatus(422);
        $this->send($this->basket(['promo' => 'SAVE10']))->assertStatus(409); // the browser did not take it off
        $online = $this->order($this->basket(['promo' => 'save10', 'total' => 990]));
        $this->assertSame(['1.10', '9.90', 'SAVE10', 165], [$online->discount_amount, $online->total_amount, $online->priced['discount_name'], $online->priced['vat']]);
        $order = $this->service()->accept($online, $this->admin)->order;
        $this->assertSame(['9.90', '1.65', 'SAVE10', null], [$order->total_amount, $order->vat_amount, $order->discount_name, $order->discount_id]);
        $this->get("/grill-house/order/{$online->token}")->assertSee('SAVE10')->assertSee('-£1.10');
    }

    public function test_promo_code_rules(): void
    {
        $this->choose();
        $promo = $this->promo(['type' => 'fixed', 'value' => '20', 'min_spend' => '12']);
        $try = fn (array $changes = []) => $this->send($this->basket($changes + ['promo' => 'SAVE10', 'total' => 100]));
        $try()->assertStatus(422)->assertJsonFragment(['message' => 'SAVE10 needs an order of at least £12.00.']);
        $promo->update(['min_spend' => '0']);
        $this->assertSame('1.00', $this->order($this->basket(['promo' => 'SAVE10', 'total' => 100]))->total_amount, 'At least £1 stays.');

        $promo->update(['max_uses' => 1]);
        $try()->assertStatus(422)->assertJsonFragment(['message' => 'SAVE10 has been used up.']);
        $this->service()->reject(OnlineOrder::sole(), 'Too busy');
        $first = $this->order($this->basket(['promo' => 'SAVE10', 'total' => 100])); // a rejected order gives its use back

        $promo->update(['max_uses' => null, 'for_whom' => 'once']);
        $try(['phone' => '07700 900555'])->assertJsonFragment(['message' => 'You have already used SAVE10.']);
        $try(['phone' => '07700 900555', 'email' => 'new@example.com'])->assertOk();
        $promo->update(['for_whom' => 'first']);
        $try(['email' => 'another@example.com'])->assertJsonFragment(['message' => 'SAVE10 is for your first order only.']); // same phone
        $this->service()->accept($first, $this->admin);

        $promo->update(['for_whom' => 'all', 'last_day' => now(tenant_timezone())->toDateString()]);
        $try()->assertOk();
        $this->travel(1)->days();
        $try()->assertJsonFragment(['message' => 'SAVE10 has ended.']);
        $this->postJson('/grill-house/checkout/promo', ['code' => 'SAVE10'])->assertStatus(422);
    }

    public function test_changing_a_basket_before_paying_does_not_use_up_a_code_or_points(): void
    {
        $this->loyalty();
        $this->promo(['max_uses' => 1, 'for_whom' => 'once']);
        $customer = $this->member(100);
        $this->choose('delivery');
        $first = $this->order($this->delivery(['promo' => 'SAVE10', 'points' => 100, 'total' => 1350 - 110 - 500]));
        $this->assertSame(0, $this->balance($customer));
        $second = $this->order($this->delivery(['promo' => 'SAVE10', 'points' => 100, 'total' => 1350 - 110 - 500, 'notes' => 'No salt']));
        $this->assertSame(['expired', 'awaiting_payment'], [$first->refresh()->state->value, $second->state->value]);
        $this->assertSame(0, $this->balance($customer));
        $this->travel(31)->minutes();
        $this->artisan('online:tend');
        $this->assertSame(100, $this->balance($customer));
    }

    // ---- Loyalty points ----

    public function test_points_are_earned_when_paid_and_handed_over_and_taken_back_on_refund(): void
    {
        $this->loyalty();
        $customer = $this->member();
        $online = $this->acceptedDelivery(tip: 300);
        $this->assertSame(0, $this->balance($customer));
        app(DeliveryService::class)->deliver($online);
        $this->assertSame(22, $this->balance($customer), '£11 of food at 2 points. Not the £2.50 delivery or the tip.');
        $this->assertTrue(LoyaltyEntry::sole()->expires_at->isSameDay(now()->addYear()));
        $this->get('/grill-house/account')->assertSee('22')->assertSee('78 more');

        // A new rate only counts from now on.
        $this->loyalty(['per_pound' => 50]);
        $line = $online->order->items()->sole();
        $refund = fn () => app(RefundService::class)->refund($online->order->refresh(), Shift::first() ?? $this->shift(), [$line->id => 1], 'card', 'Cold', true, $this->admin, $this->admin);
        $refund();
        $this->assertSame(10, $this->balance($customer), '£5.50 is left, which is 5 whole pounds.');
        $refund();
        $this->assertSame(0, $this->balance($customer));
    }

    public function test_points_for_paying_at_the_shop_wait_for_the_money(): void
    {
        $this->loyalty();
        $customer = $this->member();
        $this->choose();
        $order = $this->service()->accept($this->order($this->basket()), $this->admin)->order;
        $order->update(['status' => OrderStatus::Completed]);
        $this->assertSame(0, $this->balance($customer));
        app(OrderService::class)->pay($order, $this->shift(), [['method' => 'cash', 'amount' => 1100, 'tendered' => 1100]], $this->admin);
        $this->assertSame(22, $this->balance($customer));
    }

    public function test_spending_points(): void
    {
        $this->loyalty();
        $customer = $this->member(150);
        LoyaltyEntry::create(['customer_id' => $customer->id, 'type' => 'earned', 'points' => 80, 'remaining' => 80, 'expires_at' => now()->addMonth()]);
        LoyaltyEntry::create(['customer_id' => $customer->id, 'type' => 'earned', 'points' => 900, 'remaining' => 900, 'expires_at' => now()->subDay()]);
        $this->assertSame(230, $this->balance($customer));
        $this->choose();
        $this->send($this->basket(['points' => 50, 'total' => 850]))->assertStatus(409); // not a whole step
        $this->send($this->basket(['points' => 300, 'total' => 100]))->assertStatus(409); // more than fits this order
        $online = $this->order($this->basket(['points' => 200, 'total' => 100]));
        $this->assertSame(['10.00', '200 points', 30], [$online->discount_amount, $online->priced['discount_name'], $this->balance($customer)]);
        $this->assertSame(0, LoyaltyEntry::where('points', 80)->sole()->remaining, 'The ones that expire first go first.');
        $this->send($this->basket(['points' => 100, 'total' => 600]))->assertStatus(409); // only 30 left

        $this->service()->reject($online, 'Too busy');
        $this->service()->settle($online);
        $this->assertSame(230, $this->balance($customer));
        $this->assertSame(1, LoyaltyEntry::where('type', 'returned')->count());

        $this->post('/grill-house/account/logout');
        $this->send($this->basket(['points' => 100, 'total' => 600]))->assertStatus(409);
    }

    public function test_cancelled_order_returns_points(): void
    {
        $this->loyalty();
        $customer = $this->member(100);
        $this->choose();
        $order = $this->service()->accept($this->order($this->basket(['points' => 100, 'total' => 600])), $this->admin)->order;
        app(RefundService::class)->cancel($order, 'No show', false, $this->admin);
        $this->assertSame(100, $this->balance($customer));
    }

    public function test_guests_and_brands_without_a_scheme_get_no_points(): void
    {
        $this->loyalty();
        app(DeliveryService::class)->deliver($this->acceptedDelivery());
        $this->loyalty(['enabled' => false]);
        $this->member();
        app(DeliveryService::class)->deliver($this->acceptedDelivery());
        $this->assertSame(0, LoyaltyEntry::count());
        $this->get('/grill-house/account')->assertDontSee('Your points');
    }

    // ---- Reviews and tips ----

    public function test_review_after_delivery_shows_only_when_chosen(): void
    {
        $online = $this->acceptedDelivery();
        $url = "/grill-house/order/{$online->token}";
        $this->get($url)->assertDontSee('How was it?');
        $this->post("{$url}/review", ['rating' => 5])->assertForbidden();
        app(DeliveryService::class)->deliver($online);
        $this->get($url)->assertSee('How was it?');
        $this->post("{$url}/review", ['rating' => 9])->assertSessionHasErrors('rating');
        $this->post("{$url}/review", ['rating' => 4, 'comment' => 'Hot and <b>quick</b>'])->assertRedirect($url);
        $this->get($url)->assertSee('You gave this order 4 out of 5')->assertDontSee('How was it?');
        $this->post("{$url}/review", ['rating' => 1])->assertForbidden();
        $review = Review::sole();
        $this->assertSame(['Sam E.', 4, false], [$review->name, $review->rating, $review->is_shown]);
        $this->get('/grill-house')->assertDontSee('Hot and');

        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        Volt::test('tenant.reviews')->assertSee('Sam E.')->call('toggle', $review->id);
        $this->get('/grill-house')->assertSee('Hot and &lt;b&gt;quick&lt;/b&gt;', false)->assertSee('from 1 review. The average of all of them is 4.0');
    }

    public function test_tips_are_reported_per_driver_and_never_as_sales(): void
    {
        $shift = $this->shift();
        $driver = $this->makeUser(UserRole::Driver, $this->shop, ['name' => 'Dana Rider']);
        $online = $this->acceptedDelivery(tip: 250);
        app(DeliveryService::class)->assign($online, $driver);
        app(DeliveryService::class)->deliver($online);
        $sent = $this->acceptedDelivery(tip: 100);
        app(DeliveryService::class)->book($sent, 'q');
        app(DeliveryService::class)->deliver($sent); // the courier company pays this one

        $report = app(ShiftService::class)->report($shift);
        $this->assertSame([['name' => 'Dana Rider', 'orders' => 1, 'total' => '2.50']], $report['tips']);
        $this->assertSame(['0.00', '100.00'], [$report['gross'], $report['expected_cash']]);
        $today = now(tenant_timezone())->toDateString();
        $this->assertSame('27.00', app(ReportService::class)->sales($today, $today)['gross']);
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/grill-house/reports')->assertSee('Dana Rider')->assertSee('£2.50');
    }

    // ---- Management pages ----

    public function test_owner_manages_codes_and_points(): void
    {
        $this->actingAs($this->admin)->get('/grill-house/promo-codes')->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        foreach (['promo-codes', 'loyalty', 'reviews'] as $page) {
            $this->get("/grill-house/{$page}")->assertOk();
        }
        $form = ['code' => 'lunch 5', 'type' => 'fixed', 'value' => '5', 'min_spend' => '15', 'last_day' => '', 'max_uses' => '', 'for_whom' => 'once', 'is_active' => true];
        $page = Volt::test('tenant.promo-codes')->call('edit')->set('form', $form)->call('save')->assertHasNoErrors();
        $promo = PromoCode::sole();
        $this->assertSame(['LUNCH5', '5.00', null, 'once'], [$promo->code, $promo->value, $promo->max_uses, $promo->for_whom]);
        $page->call('edit')->set('form', $form)->call('save')->assertHasErrors('form.code');
        $page->set('form', ['code' => 'BIG', 'type' => 'percent', 'value' => '101'] + $form)->call('save')->assertHasErrors('form.value');

        $this->choose();
        $this->order($this->basket(['items' => [['item_id' => $this->burger->id, 'quantity' => 3, 'modifiers' => [], 'choices' => []]], 'promo' => 'LUNCH5', 'total' => 1150]));
        $page->call('delete', $promo->id)->assertDispatched('toast', type: 'error');
        $this->assertModelExists($promo);

        Volt::test('tenant.loyalty')->set('form.enabled', true)->set('form.per_pound', '3')->set('form.value', '2.5')->set('form.months', '')->call('save')->assertHasNoErrors();
        $this->assertEquals(['enabled' => true, 'per_pound' => 3, 'points' => 100, 'value' => '2.50', 'months' => null], $this->tenant->refresh()->loyalty);
    }
}
