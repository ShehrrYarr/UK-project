<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\PasswordReset;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\LoyaltyEntry;
use App\Models\OnlineOrder;
use App\Models\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

class CustomerAccountTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const DETAILS = ['name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'password' => 'burgers-please'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->withoutDefer();
        Mail::fake();
    }

    private function register(array $changes = []): Customer
    {
        $data = $changes + self::DETAILS;
        $this->post('/grill-house/account/register', $data)->assertSessionHasNoErrors()->assertRedirect('/grill-house/account');

        return Customer::where('email', $data['email'])->sole();
    }

    public function test_register_log_out_and_log_in(): void
    {
        $this->get('/grill-house/account')->assertRedirect('/grill-house/account/login');
        $this->post('/grill-house/account/register', ['password' => 'short'] + self::DETAILS)->assertSessionHasErrors('password');
        $customer = $this->register();
        $this->assertNotSame('burgers-please', $customer->password);
        $this->get('/grill-house/account')->assertOk()->assertSee('Hello, Sam')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/grill-house/account/login')->assertRedirect('/grill-house/account');
        $this->post('/grill-house/account/logout')->assertRedirect('/grill-house');
        $this->get('/grill-house/account')->assertRedirect('/grill-house/account/login');

        $this->post('/grill-house/account/register', self::DETAILS)->assertSessionHasErrors('email');
        $this->post('/grill-house/account/login', ['email' => 'sam@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/grill-house/account/login', ['email' => 'SAM@example.com', 'password' => 'burgers-please', 'next' => 'checkout'])->assertRedirect('/grill-house/checkout');
        $this->get('/grill-house/account')->assertOk();
    }

    public function test_guessing_passwords_is_stopped(): void
    {
        $this->register();
        $this->post('/grill-house/account/logout');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/grill-house/account/login', ['email' => 'sam@example.com', 'password' => "guess-{$i}"]);
        }
        $this->post('/grill-house/account/login', ['email' => 'sam@example.com', 'password' => 'burgers-please'])->assertSessionHasErrors('email');
        $this->assertGuest('customer');
    }

    public function test_an_account_belongs_to_one_brand_and_is_not_a_staff_login(): void
    {
        $this->register();
        $this->get("/grill-house/shops/{$this->shop->id}/pos")->assertRedirect('/grill-house/login');

        $other = $this->makeTenant('taco-town');
        $this->context()->runAs($other, function () {
            $storefront = Storefront::current();
            $storefront->update(['is_live' => true]);
            $storefront->publish();
        });
        $this->app['auth']->forgetGuards(); // a real request always starts without one
        $this->get('/taco-town/account')->assertRedirect('/taco-town/account/login');
        $this->post('/taco-town/account/login', ['email' => 'sam@example.com', 'password' => 'burgers-please'])->assertSessionHasErrors('email');
        $this->post('/taco-town/account/register', ['password' => 'another-password'] + self::DETAILS)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->context()->withoutTenant(fn () => Customer::where('email', 'sam@example.com')->count()));

        $this->context()->set($this->tenant);
        $this->app['auth']->forgetGuards();
        $this->post('/grill-house/account/login', ['email' => $this->admin->email, 'password' => 'password'])->assertSessionHasErrors('email');
    }

    public function test_reset_link_works_once_and_ends_other_logins(): void
    {
        $customer = $this->register();
        $old = session()->all();
        $this->post('/grill-house/account/logout');
        $this->post('/grill-house/account/forgot', ['email' => 'nobody@example.com'])->assertSessionHas('done');
        Mail::assertNothingSent();
        $this->post('/grill-house/account/forgot', ['email' => 'sam@example.com'])->assertSessionHas('done');
        $path = parse_url(Mail::sent(PasswordReset::class)->sole()->link, PHP_URL_PATH);
        $this->get(substr($path, 0, -1).(str_ends_with($path, 'a') ? 'b' : 'a'))->assertSee('already been used');
        $this->get($path)->assertSee('New password');
        $this->post($path, ['password' => 'a-new-password'])->assertRedirect('/grill-house/account');
        $this->get($path)->assertSee('already been used');
        $this->assertTrue(password_verify('a-new-password', $customer->refresh()->password));

        // A browser that was still logged in with the old password.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withSession($old)->get('/grill-house/account')->assertRedirect('/grill-house/account/login');
    }

    public function test_reset_link_runs_out(): void
    {
        $this->register();
        $this->post('/grill-house/account/logout');
        $this->post('/grill-house/account/forgot', ['email' => 'sam@example.com']);
        $path = parse_url(Mail::sent(PasswordReset::class)->sole()->link, PHP_URL_PATH);
        $this->travel(61)->minutes();
        $this->get($path)->assertSee('more than an hour old');
        $this->post($path, ['password' => 'a-new-password']);
        $this->assertGuest('customer');
    }

    public function test_details_and_password_changes_ask_for_the_password(): void
    {
        $customer = $this->register();
        $this->post('/grill-house/account/details', ['name' => 'Samira', 'phone' => '07700 900999', 'email' => 'sam@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('Samira', $customer->refresh()->name);
        $this->post('/grill-house/account/details', ['name' => 'Samira', 'phone' => '07700 900999', 'email' => 'new@example.com'])->assertSessionHasErrors('current_password', errorBag: 'details');
        $this->post('/grill-house/account/details', ['name' => 'Samira', 'phone' => '07700 900999', 'email' => 'new@example.com', 'current_password' => 'burgers-please'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('new@example.com', $customer->refresh()->email);
        $this->post('/grill-house/account/password', ['current_password' => 'nope', 'password' => 'fresh-password'])->assertSessionHasErrors('current_password', errorBag: 'password');
        $this->post('/grill-house/account/password', ['current_password' => 'burgers-please', 'password' => 'fresh-password'])->assertSessionHasNoErrors();
        $this->get('/grill-house/account')->assertOk();
    }

    public function test_order_is_kept_with_its_address_and_can_be_ordered_again(): void
    {
        $customer = $this->register();
        $online = $this->paidDelivery();
        $this->assertSame($customer->id, $online->customer_id);
        $this->assertSame('1 High Street', CustomerAddress::sole()->address_line1);
        $this->get('/grill-house/checkout')->assertOk()->assertSee('1 High Street')->assertSee('sam@example.com');
        $this->get('/grill-house/account')->assertSee('2 x Burger')->assertSee('Order again');

        $this->choose();
        $this->post("/grill-house/account/orders/{$online->token}/again")->assertRedirect('/grill-house/menu');
        $this->get('/grill-house/menu')->assertSee('Delivery to NW1 8AB')->assertSee('refill', false);
        $this->assertNull(session('store-refill'), 'It only goes in the basket once.');

        // Someone else's order.
        $this->post('/grill-house/account/logout');
        $this->register(['email' => 'other@example.com']);
        $this->post("/grill-house/account/orders/{$online->token}/again")->assertNotFound();
        $address = CustomerAddress::sole();
        $this->post("/grill-house/account/addresses/{$address->id}/delete");
        $this->assertModelExists($address);
    }

    public function test_deleting_the_account_keeps_the_shops_records(): void
    {
        $customer = $this->register();
        $online = $this->paidDelivery();
        LoyaltyEntry::create(['customer_id' => $customer->id, 'type' => 'earned', 'points' => 5, 'remaining' => 5]);
        $this->post('/grill-house/account/delete', ['current_password' => 'wrong'])->assertSessionHasErrors('current_password', errorBag: 'delete');
        $this->post('/grill-house/account/delete', ['current_password' => 'burgers-please'])->assertRedirect('/grill-house');
        $this->assertSame([0, 0, 0], [Customer::count(), CustomerAddress::count(), LoyaltyEntry::count()]);
        $this->assertNull(OnlineOrder::findOrFail($online->id)->customer_id);
        $this->assertGuest('customer');
        $this->service()->accept($online, $this->admin)->order->update(['status' => 'completed']);
        $this->assertSame(0, LoyaltyEntry::count());
    }

    public function test_no_accounts_while_the_storefront_is_off(): void
    {
        Storefront::current()->update(['is_live' => false]);
        $this->get('/grill-house/account/login')->assertNotFound();
        $this->post('/grill-house/account/register', self::DETAILS)->assertNotFound();
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/grill-house/account')->assertNotFound();
    }
}
