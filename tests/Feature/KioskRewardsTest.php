<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\KioskOrder;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Storefront;
use App\Services\CustomerAccounts;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Support\KioskSignIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\BuildsKiosk;
use Tests\TestCase;

/** Promo codes and points at a kiosk, and signing in there with a phone. */
class KioskRewardsTest extends TestCase
{
    use BuildsKiosk, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildKiosk();
    }

    public function test_a_promo_code_takes_money_off(): void
    {
        $this->promo();
        $this->api('POST', '/kiosk/price', $this->meal(['promo' => ' save10 ']))->assertOk()->assertJsonPath('subtotal', 1200)->assertJsonPath('discount', 120)
            ->assertJsonPath('total', 1080)->assertJsonPath('promo', ['code' => 'SAVE10', 'text' => '10% off'])->assertJsonPath('points', null);
        $this->api('POST', '/kiosk/price', $this->meal(['promo' => 'NOPE']))->assertUnprocessable()->assertJsonPath('reason', 'promo');
        $this->api('POST', '/kiosk/orders', $this->meal(['promo' => 'SAVE10']))->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $order = $this->ordered(['promo' => 'SAVE10', 'total' => 1080])->order;
        $this->assertSame(['10.80', '1.20'], [$order->total_amount, $order->discount_amount]);
        $this->actingAs($this->makeUser(UserRole::SuperAdmin), 'web');
        Volt::test('tenant.promo-codes')->assertSee('SAVE10')->assertSee('£1.20');
    }

    public function test_the_last_use_of_a_code_is_counted_at_kiosks_too_and_given_back_when_nobody_pays(): void
    {
        $promo = $this->promo(['max_uses' => 1]);
        $waiting = $this->ordered(['promo' => 'SAVE10', 'total' => 1080]);
        $this->assertSame('SAVE10 has been used up.', $promo->problem());
        $this->api('POST', '/kiosk/price', $this->meal(['promo' => 'SAVE10']))->assertUnprocessable();
        $this->travel(31)->minutes();
        $this->artisan('kiosk:tend');
        $this->assertSame(KioskOrder::CLOSED, $waiting->refresh()->state);
        $this->assertNull($promo->problem());
    }

    public function test_codes_for_new_customers_need_a_phone(): void
    {
        $this->promo(['for_whom' => 'once']);
        $this->api('POST', '/kiosk/price', $this->meal(['promo' => 'SAVE10']))->assertUnprocessable()->assertJsonPath('reason', 'promo')
            ->assertJsonPath('message', 'Scan the code with your phone and sign in to use SAVE10.');
        $token = $this->signedIn($this->member());
        $this->ordered(['promo' => 'SAVE10', 'total' => 1080, 'customer' => $token]);
        $this->api('POST', '/kiosk/price', $this->meal(['promo' => 'SAVE10', 'customer' => $token]))->assertUnprocessable()->assertJsonPath('message', 'You have already used SAVE10.');
    }

    public function test_a_phone_signs_in_and_the_kiosk_learns_only_the_first_name_and_the_points(): void
    {
        $this->loyalty();
        $this->api('GET', '/kiosk/bundle')->assertJsonPath('sign_in', true)->assertJsonPath('points.step', 100);
        $start = $this->api('POST', '/kiosk/customer')->assertCreated();
        $token = $start->json('token');
        $path = parse_url($start->json('address'), PHP_URL_PATH);
        $this->assertStringContainsString('<svg', $start->json('qr'));
        $this->assertStringNotContainsString($token, $start->json('address'));
        $this->state($token, 'waiting');

        // Not logged in yet: first the login page, then back here.
        $this->get($path)->assertRedirect(route('store.login', ['tenant_slug' => 'grill-house', 'next' => 'kiosk']));
        $this->state($token, 'opened');
        $this->travel(5)->minutes(); // someone who has to create an account needs longer than the code is on the screen
        $this->post('/grill-house/account/register', ['next' => 'kiosk', 'name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'password' => 'burgers-please'])
            ->assertSessionHasNoErrors()->assertRedirect(route('store.kiosk', ['tenant_slug' => 'grill-house', 'code' => basename($path)]));
        $this->context()->set($this->tenant, $this->shop);
        $this->give(Customer::sole(), 250);
        $this->get($path)->assertOk()->assertSee($start->json('number'))->assertSee($this->shop->name)->assertHeader('X-Robots-Tag', 'noindex');
        $this->state($token, 'opened');
        $this->post($path)->assertOk()->assertSee('You are signed in');

        $answer = $this->state($token, 'signed_in')->assertJsonPath('name', 'Sam')->assertJsonPath('points.balance', 250);
        $this->assertStringNotContainsString('sam@example.com', $answer->getContent());
        // The code is used up: a photo of the screen is worth nothing now.
        $this->get($path)->assertOk()->assertSee('This code has run out');
        $this->post($path)->assertSee('This code has run out');

        $this->api('POST', '/kiosk/customer/end', ['customer' => $token])->assertOk();
        $this->state($token, 'ended');
        $this->api('POST', '/kiosk/price', $this->meal(['customer' => $token]))->assertConflict()->assertJsonPath('reason', 'customer_gone');
    }

    public function test_codes_and_visits_run_out_and_belong_to_one_kiosk_and_one_brand(): void
    {
        $this->loyalty();
        $unused = $this->api('POST', '/kiosk/customer')->json();
        $this->travel(4)->minutes();
        $this->state($unused['token'], 'ended');
        $this->get(parse_url($unused['address'], PHP_URL_PATH))->assertSee('This code has run out');

        $member = $this->member(300);
        $token = $this->signedIn($member);
        $other = $this->linkKiosk((string) Str::uuid());
        $this->api('POST', '/kiosk/customer/state', ['customer' => $token], $other)->assertJsonPath('state', 'ended');
        $this->api('POST', '/kiosk/price', $this->meal(['customer' => $token]), $other)->assertConflict();
        $this->travel(31)->minutes();
        $this->state($token, 'ended');

        $code = basename($this->api('POST', '/kiosk/customer')->json('address'));
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $this->assertNull(KioskSignIn::open($rival->id, $code));
        $this->assertFalse(KioskSignIn::confirm($rival->id, $code, $member));
    }

    public function test_points_are_spent_and_come_back_when_the_order_does_not_go_ahead(): void
    {
        $this->loyalty();
        $sam = $this->member(250);
        $token = $this->signedIn($sam);
        $this->api('POST', '/kiosk/price', $this->meal(['customer' => $token]))->assertOk()->assertJsonPath('points.usable', 200)->assertJsonPath('points.earns', 24);
        $this->api('POST', '/kiosk/price', $this->meal(['points' => 200]))->assertConflict();
        $this->api('POST', '/kiosk/price', $this->meal(['points' => 300, 'customer' => $token]))->assertConflict();
        $points = ['points' => 200, 'total' => 200, 'customer' => $token];

        $refused = $this->ordered($points + ['payment' => 'card']);
        $this->assertSame(50, $this->balance($sam));
        $this->api('POST', "/kiosk/orders/{$refused->client_uuid}/test-payment", ['approve' => false])->assertJsonPath('state', 'closed');
        $this->assertSame(250, $this->balance($sam));

        $this->ordered($points);
        $this->assertSame(50, $this->balance($sam));
        $this->travel(31)->minutes();
        $this->artisan('kiosk:tend');
        $this->artisan('kiosk:tend');
        $this->assertSame(250, $this->balance($sam));

        $token = $this->signedIn($sam);
        $staff = $this->ordered(['customer' => $token] + $points);
        app(RefundService::class)->cancel($staff->order, 'Changed their mind', false, $this->cashier);
        $this->assertSame(250, $this->balance($sam));
    }

    public function test_points_are_earned_once_the_food_is_handed_over(): void
    {
        $this->loyalty();
        $sam = $this->member(100);
        $token = $this->signedIn($sam);
        $counter = $this->ordered(['customer' => $token]);
        app(OrderService::class)->pay($counter->order, $this->shift, [['method' => 'cash', 'amount' => 1200]], $this->cashier);
        $card = $this->paidByCard(['customer' => $token, 'points' => 100, 'total' => 700]);
        $this->assertSame(0, $this->balance($sam));
        foreach ([$counter, $card] as $kiosk) {
            Order::findOrFail($kiosk->refresh()->order_id)->update(['status' => OrderStatus::Completed]);
        }
        $this->assertSame(24 + 14, $this->balance($sam));

        // Deleting the account leaves the shop's orders alone.
        app(CustomerAccounts::class)->delete($sam);
        $this->assertNull($card->refresh()->customer_id);
        $this->assertSame(2, Order::count());
    }

    public function test_a_brand_without_a_website_has_no_phone_sign_in(): void
    {
        $this->loyalty();
        Storefront::current()->delete(); // a new brand that has never opened that page
        $this->api('GET', '/kiosk/bundle')->assertOk()->assertJsonPath('sign_in', false);
        $this->api('POST', '/kiosk/customer')->assertNotFound();
        $this->api('POST', '/kiosk/orders', $this->meal())->assertCreated();
    }

    private function state(string $token, string $state): TestResponse
    {
        return $this->api('POST', '/kiosk/customer/state', ['customer' => $token])->assertOk()->assertJsonPath('state', $state);
    }

    private function signedIn(Customer $customer): string
    {
        $start = $this->api('POST', '/kiosk/customer')->assertCreated()->json();
        $this->assertTrue(KioskSignIn::confirm($this->tenant->id, basename($start['address']), $customer));

        return $start['token'];
    }

    private function promo(array $changes = []): PromoCode
    {
        return PromoCode::create($changes + ['code' => 'SAVE10', 'type' => 'percent', 'value' => '10', 'min_spend' => '5'])->refresh();
    }

    private function loyalty(): void
    {
        $this->tenant->update(['loyalty' => ['enabled' => true, 'per_pound' => 2, 'points' => 100, 'value' => '5.00', 'months' => 12]]);
    }

    private function member(int $points = 0): Customer
    {
        $customer = Customer::create(['name' => 'Sam Example', 'phone' => '07700900123', 'email' => 'sam@example.com', 'password' => 'burgers-please']);
        if ($points) {
            $this->give($customer, $points);
        }

        return $customer;
    }

    private function give(Customer $customer, int $points): void
    {
        LoyaltyEntry::create(['customer_id' => $customer->id, 'type' => 'earned', 'points' => $points, 'remaining' => $points, 'expires_at' => now()->addYear()]);
    }

    private function balance(Customer $customer): int
    {
        return app(LoyaltyService::class)->balance($customer);
    }
}
