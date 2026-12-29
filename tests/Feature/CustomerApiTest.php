<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Mail\PasswordReset;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerToken;
use App\Models\LoyaltyEntry;
use App\Models\MenuItem;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\OnlineOrder;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\ShopStock;
use App\Models\Storefront;
use App\Models\Tenant;
use App\Support\TrackedOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** /api/v1/store/{brand}, as the customer app uses it. */
class CustomerApiTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const SAM = ['name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'password' => 'burgers-please', 'device_name' => 'Phone'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->withoutDefer();
        Mail::fake();
    }

    /** A request from an app: no session, no cookies, only a token. */
    private function api(string $method, string $path = '', array $data = [], ?string $token = null, string $brand = 'grill-house'): TestResponse
    {
        app('auth')->forgetGuards();
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null]);
        $response = $this->json($method, "/api/v1/store/{$brand}{$path}", $data, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
        $this->context()->set($this->tenant);

        return $response;
    }

    private function register(array $changes = []): string
    {
        return $this->api('POST', '/account/register', $changes + self::SAM)->assertCreated()->json('token');
    }

    /** What the app sends; the shop is in the address. */
    private function order(array $basket, ?string $token = null): TestResponse
    {
        unset($basket['shop_id']);

        return $this->api('POST', "/shops/{$this->shop->id}/orders", $basket, $token);
    }

    private function price(array $data, ?string $token = null): TestResponse
    {
        return $this->api('POST', "/shops/{$this->shop->id}/price", $data + ['items' => $this->basket()['items']], $token);
    }

    private function openedBrand(string $slug): Tenant
    {
        $tenant = $this->makeTenant($slug);
        $this->context()->runAs($tenant, function () {
            Storefront::current()->update(['is_live' => true]);
            Storefront::current()->publish();
        });

        return $tenant;
    }

    private function points(int $points): void
    {
        $this->tenant->update(['loyalty' => ['enabled' => true, 'per_pound' => 2, 'points' => 100, 'value' => '5.00', 'months' => 12]]);
        LoyaltyEntry::create(['customer_id' => Customer::sole()->id, 'type' => 'earned', 'points' => $points, 'remaining' => $points, 'expires_at' => now()->addMonth()]);
    }

    public function test_home_shows_the_brand_its_pictures_and_its_shops(): void
    {
        $this->makeShop('OFF', ['online_enabled' => false]);
        $home = $this->api('GET')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('brand.name', 'Grill House')->assertJsonPath('colours.brand', '#ffd400')->assertJsonPath('colours.on_brand', '#111111')
            ->assertJsonPath('offers', [])->assertJsonPath('points', null)->assertJsonPath('about', null)->assertJsonCount(1, 'shops')
            ->assertJsonPath('shops.0.collection.open', true)->assertJsonPath('shops.0.collection.hours', '00:00 to 00:00');
        $this->assertStringEndsWith('burger-trio.jpg', $home->json('banners.0.image'), 'Without banners the front page picture is used.');

        $storefront = Storefront::current();
        $offer = ['title' => 'Two for one', 'text' => '', 'code' => '', 'last_day' => now()->toDateString(), 'image' => 'storefront/1/a.jpg'];
        $storefront->update(['content' => ['banners' => [['title' => 'New', 'image' => 'storefront/1/b.jpg']], 'offers' => [$offer, ['title' => 'Over', 'last_day' => now()->subDay()->toDateString()] + $offer, ['title' => 'Old kind', 'text' => 'No picture']]]]);
        $this->api('GET')->assertJsonPath('offers', []);
        $storefront->publish();
        $home = $this->api('GET')->assertJsonCount(1, 'banners')->assertJsonPath('banners.0.title', 'New')->assertJsonPath('offers.0.last_day', now()->toDateString())->assertJsonPath('offers.1.image', null);
        $this->assertSame(['Two for one', 'Old kind'], array_column($home->json('offers'), 'title'));
        $this->assertStringEndsWith('/storage/storefront/1/a.jpg', $home->json('offers.0.image'));
        $this->get('/grill-house')->assertSee('Two for one')->assertSee('Old kind')->assertDontSee('<h3>Over</h3>', false);
    }

    public function test_shops_near_a_postcode(): void
    {
        $this->api('POST', '/shops-near', ['postcode' => 'nw18ab'])->assertOk()->assertJsonPath('postcode', 'NW1 8AB')->assertJsonPath('shops.0.miles', 0);
        $this->api('POST', '/shops-near')->assertUnprocessable()->assertJsonValidationErrors('lat');
        Http::fake(['*' => Http::response([], 404)]);
        $this->api('POST', '/shops-near', ['postcode' => 'ZZ99 9ZZ'])->assertUnprocessable()->assertJsonValidationErrors('postcode');
    }

    public function test_menu_has_everything_needed_to_choose_and_nothing_private(): void
    {
        $this->beef->update(['allergens' => ['milk']]);
        $hidden = $this->makeMenuItem($this->shop, 'Secret burger', [], ['is_online' => false]);
        $small = $this->makeMenuItem($this->shop, 'Small fries', [], ['is_online' => false]);
        $meal = $this->makeMenuItem($this->shop, 'Meal', [], ['type' => 'combo', 'image_path' => 'menu/1/meal.jpg', 'sort_order' => 5]);
        $slot = ComboSlot::create(['shop_id' => $this->shop->id, 'menu_item_id' => $meal->id, 'name' => 'Side', 'quantity' => 1, 'sort_order' => 0]);
        ComboSlotOption::create(['shop_id' => $this->shop->id, 'combo_slot_id' => $slot->id, 'menu_item_id' => $small->id, 'upcharge' => '0', 'is_default' => true, 'sort_order' => 0]);
        $group = ModifierGroup::create(['shop_id' => $this->shop->id, 'name' => 'Extras', 'min_select' => 0, 'max_select' => 2]);
        Modifier::create(['shop_id' => $this->shop->id, 'modifier_group_id' => $group->id, 'name' => 'Cheese', 'price' => '0.50', 'action' => 'add', 'ingredient_id' => $this->beef->id, 'ingredient_qty' => '10']);
        $this->burger->modifierGroups()->attach($group->id, ['tenant_id' => $this->tenant->id, 'shop_id' => $this->shop->id, 'sort_order' => 0]);
        $this->burger->update(['liked_rank' => 0, 'featured_rank' => 1]);
        $meal->update(['featured_rank' => 0]);

        $path = "/shops/{$this->shop->id}/menu";
        $answer = $this->api('GET', $path)->assertOk()->assertDontSee('Secret burger')->assertDontSee('ingredient')->assertDontSee('tax_name')
            ->assertJsonPath('checkout.in_person', ['delivery' => false, 'collection' => true])->assertJsonPath('checkout.gateway', 'simulated')->assertJsonPath('checkout.promo_codes', false)
            ->assertJsonPath('menu.categories.0.items', [$this->burger->id, $meal->id])
            ->assertJsonPath('menu.highlights.0', ['id' => 'liked', 'name' => 'Most liked', 'items' => [$this->burger->id]])
            ->assertJsonPath('menu.highlights.1.items', [$meal->id, $this->burger->id])
            ->assertJsonPath('menu.suggestions', [$this->burger->id, $meal->id])
            ->assertJsonPath('menu.groups.0.modifiers.0.price', 50);
        $this->assertStringEndsWith('/storage/menu/1/meal.jpg', $answer->json('menu.categories.0.image'), 'Without its own picture a category shows one of its dishes.');
        $items = array_column($answer->json('menu.items'), null, 'id');
        $this->assertSame([550, false, false, ['Milk']], [$items[$this->burger->id]['price'], $items[$this->burger->id]['sold_out'], $items[$this->burger->id]['only_in_meals'], $items[$this->burger->id]['allergens']]);
        $this->assertNull($items[$meal->id]['allergens'], 'A meal must not look free of allergens.');
        $this->assertTrue($items[$small->id]['only_in_meals']);
        $this->assertArrayNotHasKey($hidden->id, $items);

        $hash = $answer->json('menu_hash');
        $this->api('GET', "{$path}?hash={$hash}")->assertOk()->assertJsonPath('menu', null)->assertJsonPath('shop.name', 'Shop CAM');
        $this->shop->update(['block_out_of_stock' => true]);
        ShopStock::query()->update(['quantity' => '50']);
        $this->burger->category->update(['description' => 'From the grill', 'image_path' => 'menu/1/food.jpg']);
        $answer = $this->api('GET', "{$path}?hash={$hash}")->assertJsonPath('menu.categories.0.description', 'From the grill')->assertJsonPath('menu.suggestions', [$meal->id]);
        $this->assertStringEndsWith('food.jpg', $answer->json('menu.categories.0.image'));

        // The meal's allergens are known once its dishes are chosen.
        $small->recipes()->create(['shop_id' => $this->shop->id, 'ingredient_id' => $this->beef->id, 'quantity_required' => '1']);
        $this->price(['items' => [['item_id' => $meal->id, 'quantity' => 1, 'choices' => [['slot_id' => $slot->id, 'item_id' => $small->id]]]]])->assertOk()->assertJsonPath('lines.0.allergens', ['Milk']);
    }

    public function test_guest_orders_for_pickup_and_follows_it_to_the_review(): void
    {
        $this->price([])->assertOk()->assertJson(['subtotal' => 1100, 'total' => 1100, 'vat' => 183, 'discount' => 0, 'fees' => [], 'delivery' => null, 'promo' => null, 'points' => null, 'lines' => [['quantity' => 2, 'amount' => 1100]]]);
        $basket = $this->basket(['notes' => 'No ketchup']);
        $token = $this->order($basket)->assertOk()->assertJson(['stage' => 'placed', 'pay' => null])->json('token');
        $this->order($basket)->assertOk()->assertJsonPath('token', $token);
        $this->assertSame(1, OnlineOrder::count(), 'Sending it twice stores it once.');
        $this->order(['notes' => 'Changed'] + $basket)->assertConflict()->assertJsonPath('reason', 'already_sent');

        $first = $this->api('GET', "/orders/{$token}/status")->assertOk()->assertJsonPath('check_seconds', 8)->json('key');
        $this->api('GET', "/orders/{$token}")->assertOk()->assertJson(['headline' => 'Order sent', 'order_no' => null, 'service' => 'collection', 'total' => 1100, 'dishes' => 2, 'summary' => '2 x Burger',
            'payment' => 'Pay when you pick up', 'delivery' => null, 'can_review' => false, 'finished' => false, 'shop' => ['name' => 'Shop CAM', 'phone' => '020 7946 0101', 'postcode' => 'NW1 8AB']]);

        $online = $this->service()->accept(OnlineOrder::sole(), $this->admin, 20);
        $this->assertNotSame($first, $this->api('GET', "/orders/{$token}/status")->assertJsonPath('check_seconds', 15)->json('key'));
        $this->api('GET', "/orders/{$token}")->assertJson(['headline' => 'Order confirmed', 'order_no' => 'W-0001', 'steps' => [['name' => 'Sent', 'reached' => true], ['name' => 'Confirmed', 'reached' => true], ['name' => 'Cooking', 'reached' => false]]])
            ->assertJsonPath('due_at', $online->due_at->toIso8601ZuluString());
        $this->api('POST', "/orders/{$token}/review", ['rating' => 5])->assertForbidden();

        $online->order->update(['status' => OrderStatus::Completed]);
        $this->api('GET', "/orders/{$token}/status")->assertJsonPath('check_seconds', null);
        $this->api('POST', "/orders/{$token}/review", ['rating' => 6])->assertUnprocessable()->assertJsonValidationErrors('rating');
        $this->api('POST', "/orders/{$token}/review", ['rating' => 4, 'comment' => 'Good'])->assertOk()->assertJson(['rating' => 4, 'can_review' => false, 'finished' => true]);
        $this->assertSame(['Sam E.', 4], [Review::sole()->name, Review::sole()->rating]);
        $this->api('POST', "/orders/{$token}/review", ['rating' => 1])->assertForbidden();
    }

    public function test_delivery_is_paid_by_card_and_charged_when_accepted(): void
    {
        $this->api('POST', "/shops/{$this->shop->id}/delivery", ['postcode' => 'nw1 8ab'])->assertOk()->assertExactJson(['postcode' => 'NW1 8AB', 'fee' => 250, 'min_order' => 1000]);
        $this->price(['service' => 'delivery', 'postcode' => 'NW1 8AB'])->assertJson(['total' => 1350, 'fees' => [['name' => 'Delivery', 'amount' => 250]], 'delivery' => ['fee' => 250]]);
        $token = $this->register();
        $answer = $this->order($this->delivery(['tip' => 200]), $token)->assertOk()->assertJson(['stage' => 'awaiting_payment', 'pay' => ['gateway' => 'simulated', 'amount' => 1550]]);
        $order = $answer->json('token');
        $this->assertNotEmpty($answer->json('pay.secret'));
        $this->api('GET', '/orders', [], $token)->assertOk()->assertExactJson([]);

        $this->api('POST', "/orders/{$order}/test-payment")->assertOk()->assertJson(['stage' => 'placed', 'tip' => 200, 'total' => 1550, 'payment' => 'Card approved. You are charged when the shop confirms',
            'delivery' => ['address' => '1 High Street, London, NW1 8AB', 'map_url' => null], 'fees' => [['name' => 'Delivery', 'amount' => 250]]]);
        $this->service()->accept(OnlineOrder::sole(), $this->admin);
        $this->api('GET', "/orders/{$order}")->assertJson(['payment' => 'Paid by card', 'stage' => 'accepted']);
        $this->api('GET', '/orders', [], $token)->assertJsonCount(1)->assertJsonPath('0.token', $order)->assertJsonPath('0.shop.name', 'Shop CAM')->assertJsonMissingPath('0.lines');
        $this->api('GET', '/account', [], $token)->assertJsonPath('addresses.0.address_line1', '1 High Street');
    }

    public function test_checkout_refuses_what_it_should(): void
    {
        $this->order($this->basket(['total' => 1000]))->assertConflict()->assertJsonPath('reason', 'menu_changed');
        $this->order(array_diff_key($this->basket(), ['service' => 1]))->assertUnprocessable()->assertJsonValidationErrors('service');
        $this->order($this->basket(['phone' => 'none', 'email' => 'no', 'items' => []]))->assertJsonValidationErrors(['phone', 'email', 'items']);
        $this->order(array_diff_key($this->delivery(), ['address_line1' => 1]))->assertJsonValidationErrors('address_line1');
        $this->order($this->delivery(['payment' => 'in_person']))->assertUnprocessable()->assertJsonPath('reason', 'payment_method');
        $this->price(['service' => 'delivery', 'postcode' => 'NW1 8AB', 'items' => [['item_id' => $this->burger->id, 'quantity' => 1]]])->assertUnprocessable()->assertJsonPath('reason', 'below_minimum');
        $this->api('POST', "/shops/{$this->shop->id}/delivery", ['postcode' => 'nonsense'])->assertUnprocessable()->assertJsonValidationErrors('postcode');
        $this->order($this->basket(['points' => 100]))->assertUnauthorized()->assertJsonPath('reason', 'signed_out');

        $far = Http::response(['result' => ['latitude' => 53.48, 'longitude' => -2.23]]);
        Http::fake(['*/postcodes/M1%201AE' => $far]);
        $this->api('POST', "/shops/{$this->shop->id}/delivery", ['postcode' => 'M1 1AE'])->assertUnprocessable()->assertJson(['reason' => 'delivery', 'message' => 'Shop CAM does not deliver to M1 1AE.']);
        $this->order($this->delivery(['postcode' => 'M1 1AE']))->assertUnprocessable()->assertJsonPath('reason', 'delivery');

        $this->shop->update(['online_paused_until' => now()->addHour()]);
        $this->order($this->basket())->assertConflict()->assertJsonPath('reason', 'closed');
        $this->shop->update(['online_enabled' => false]);
        $this->order($this->basket())->assertNotFound()->assertJsonPath('reason', 'unknown_shop');
        $this->api('GET', "/shops/{$this->shop->id}/menu")->assertNotFound();
        $this->assertSame(0, OnlineOrder::count());
    }

    public function test_promo_codes_and_points_lower_the_price_the_same_way_as_the_order(): void
    {
        PromoCode::create(['code' => 'TENOFF', 'type' => 'percent', 'value' => '10']);
        $this->api('POST', '/promo', ['code' => 'ten off'])->assertOk()->assertJson(['code' => 'TENOFF', 'text' => '10% off']);
        $this->api('POST', '/promo', ['code' => 'NOPE'])->assertUnprocessable()->assertJsonValidationErrors('promo');
        $this->price(['promo' => 'NOPE'])->assertUnprocessable()->assertJsonPath('reason', 'promo');

        $token = $this->register();
        $this->points(450);
        // £11.00, less 10% is £9.90; £1 must stay, so one step of £5 fits.
        $this->price(['promo' => 'TENOFF'], $token)->assertOk()->assertJson(['discount' => 110, 'total' => 990, 'promo' => ['code' => 'TENOFF'], 'points' => ['balance' => 450, 'usable' => 100, 'earns' => 18]]);
        $this->price([], $token)->assertJsonPath('points.usable', 200);
        $this->price(['promo' => 'TENOFF', 'points' => 100], $token)->assertJson(['discount' => 610, 'total' => 490, 'discount_name' => 'TENOFF and 100 points']);
        $this->price(['points' => 500], $token)->assertConflict();
        $this->price(['points' => 100])->assertConflict();

        $order = $this->order($this->basket(['promo' => 'TENOFF', 'points' => 100, 'total' => 490]), $token)->assertOk()->json('token');
        $this->api('GET', '/account', [], $token)->assertJsonPath('points.balance', 350)->assertJsonPath('points.worth', 1500)->assertJsonPath('points.expiring.points', 350);
        $this->api('GET', "/orders/{$order}")->assertJson(['discount' => 610, 'discount_name' => 'TENOFF and 100 points']);
    }

    public function test_an_unpaid_checkout_is_replaced_and_gives_its_points_back(): void
    {
        $token = $this->register();
        $this->points(100);
        $card = ['payment' => 'card', 'points' => 100, 'total' => 600];
        $first = $this->order($this->basket($card), $token)->json('token');
        $this->order($this->basket($card), $token)->assertConflict();
        $this->order($this->basket($card + ['replaces' => $first]), $token)->assertOk();
        $this->assertSame(OnlineOrderState::Expired, OnlineOrder::firstWhere('token', $first)->state);
    }

    public function test_account_from_sign_up_to_deletion(): void
    {
        $this->api('POST', '/account/register', ['password' => 'short'] + self::SAM)->assertJsonValidationErrors('password');
        $phone = $this->register();
        $this->assertNotSame($phone, CustomerToken::sole()->token_hash, 'The token itself is not stored.');
        $this->api('POST', '/account/register', self::SAM)->assertJsonValidationErrors('email');
        $this->api('POST', '/account/login', ['email' => 'sam@example.com', 'password' => 'wrong'])->assertJsonValidationErrors('email');
        $tablet = $this->api('POST', '/account/login', ['email' => 'SAM@example.com', 'password' => 'burgers-please'])->assertCreated()->assertJsonPath('customer', ['name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com'])->json('token');

        $details = ['name' => 'Samira', 'phone' => '07700 900999', 'email' => 'new@example.com'];
        $this->api('POST', '/account/details', $details, $phone)->assertJsonValidationErrors('current_password');
        $this->api('POST', '/account/details', $details + ['current_password' => 'burgers-please'], $phone)->assertOk()->assertJsonPath('customer.email', 'new@example.com');

        $this->api('POST', '/account/password', ['current_password' => 'wrong', 'password' => 'fresh-password'], $phone)->assertJsonValidationErrors('current_password');
        $new = $this->api('POST', '/account/password', ['current_password' => 'burgers-please', 'password' => 'fresh-password'], $phone)->assertOk()->json('token');
        foreach ([$phone, $tablet] as $old) {
            $this->api('GET', '/account', [], $old)->assertUnauthorized()->assertJsonPath('reason', 'signed_out');
        }
        $this->assertSame('Phone', CustomerToken::sole()->device_name);

        $online = OnlineOrder::firstWhere('token', $this->order($this->delivery(), $new)->json('token'));
        $this->api('DELETE', '/account/addresses/'.CustomerAddress::sole()->id, [], $new)->assertOk()->assertJsonPath('addresses', []);
        $this->api('POST', '/account/delete', ['current_password' => 'wrong'], $new)->assertJsonValidationErrors('current_password');
        $this->api('POST', '/account/delete', ['current_password' => 'fresh-password'], $new)->assertOk();
        $this->api('GET', '/account', [], $new)->assertUnauthorized();
        $this->assertSame([0, 0, null], [Customer::count(), CustomerToken::count(), $online->refresh()->customer_id]);
    }

    public function test_signing_out_and_not_using_the_app_end_one_phone(): void
    {
        $phone = $this->register();
        $other = $this->api('POST', '/account/login', self::SAM)->json('token');
        $this->api('POST', '/account/logout', [], $phone)->assertOk();
        $this->api('GET', '/account', [], $phone)->assertUnauthorized();
        $this->travel(170)->days();
        $this->api('GET', '/account', [], $other)->assertOk();
        $this->travel(170)->days();
        $this->api('GET', '/account', [], $other)->assertOk();
        $this->travel(181)->days();
        $this->api('GET', '/account', [], $other)->assertUnauthorized();
        $this->api('GET', '', [], $other)->assertUnauthorized();
        $this->api('GET')->assertOk();
    }

    public function test_forgotten_password_by_email_signs_out_the_app(): void
    {
        $phone = $this->register();
        $message = $this->api('POST', '/account/forgot', ['email' => 'nobody@example.com'])->assertOk()->json('message');
        Mail::assertNothingSent();
        $this->api('POST', '/account/forgot', ['email' => 'sam@example.com'])->assertOk()->assertJsonPath('message', $message);
        URL::defaults(['tenant_slug' => 'grill-house']);
        $this->post(parse_url(Mail::sent(PasswordReset::class)->sole()->link, PHP_URL_PATH), ['password' => 'a-new-password'])->assertRedirect('/grill-house/account');
        $this->api('GET', '/account', [], $phone)->assertUnauthorized();
    }

    public function test_an_old_order_becomes_a_new_basket_without_what_is_gone(): void
    {
        $wrap = $this->makeMenuItem($this->shop, 'Wrap');
        $token = $this->register();
        $items = [['item_id' => $this->burger->id, 'quantity' => 1, 'modifiers' => [], 'choices' => []], ['item_id' => $wrap->id, 'quantity' => 1, 'modifiers' => [], 'choices' => []]];
        $order = $this->order($this->basket(['items' => $items]), $token)->json('token');
        $this->api('POST', "/orders/{$order}/again", [], $token)->assertOk()->assertJson(['shop_id' => $this->shop->id, 'missing' => 0])->assertJsonCount(2, 'items');
        $wrap->update(['is_active' => false]);
        $this->api('POST', "/orders/{$order}/again", [], $token)->assertJsonPath('missing', 1)->assertJsonPath('items.0.item_id', $this->burger->id);
        $this->assertSame(1, MenuItem::where('is_active', false)->count());
        $this->api('POST', "/orders/{$order}/again")->assertNotFound();

        // Someone who ordered as a guest and signs in later can still order the same again.
        $guest = $this->order($this->basket(['total' => 550, 'items' => [$items[0]]]))->json('token');
        $this->api('POST', "/orders/{$guest}/again")->assertOk()->assertJsonCount(1, 'items');
        $this->api('POST', "/orders/{$guest}/again", [], $token)->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_nobody_sees_another_customers_things(): void
    {
        $sam = $this->register();
        $order = $this->order($this->delivery(), $sam)->json('token');
        $kim = $this->register(['email' => 'kim@example.com']);
        $address = CustomerAddress::sole();
        $this->api('GET', '/orders', [], $kim)->assertExactJson([]);
        $this->api('POST', "/orders/{$order}/again", [], $kim)->assertNotFound()->assertJsonPath('reason', 'unknown_order');
        $this->api('DELETE', "/account/addresses/{$address->id}", [], $kim)->assertOk();
        $this->assertModelExists($address);
        $this->api('GET', '/orders/'.str_repeat('x', 40))->assertNotFound()->assertJsonPath('reason', 'unknown_order');
        foreach (['/orders', '/account'] as $path) {
            $this->api('GET', $path)->assertUnauthorized()->assertJsonPath('reason', 'signed_out');
        }
    }

    public function test_one_brand_never_opens_another(): void
    {
        $token = $this->register();
        $order = $this->order($this->basket(), $token)->json('token');
        $taco = $this->openedBrand('taco-town');
        foreach (['', '/account', '/orders'] as $path) {
            $this->api('GET', $path, [], $token, 'taco-town')->assertUnauthorized();
        }
        $this->api('POST', '/account/login', self::SAM, null, 'taco-town')->assertJsonValidationErrors('email');
        $this->api('GET', "/orders/{$order}", [], null, 'taco-town')->assertNotFound();
        $this->api('GET', "/orders/{$order}/status", [], null, 'taco-town')->assertNotFound();
        $this->api('GET', "/shops/{$this->shop->id}/menu", [], null, 'taco-town')->assertNotFound()->assertJsonPath('reason', 'unknown_shop');
        $this->api('POST', "/shops/{$this->shop->id}/orders", $this->basket(), null, 'taco-town')->assertNotFound();
        $this->api('GET', '', [], null, 'taco-town')->assertOk()->assertJsonPath('shops', []);
        $this->api('POST', '/account/register', self::SAM, null, 'taco-town')->assertCreated();

        $taco->update(['is_active' => false]);
        $this->api('GET', '', [], null, 'taco-town')->assertForbidden()->assertJsonPath('reason', 'suspended');
        $this->api('GET', '', [], null, 'nobody')->assertNotFound()->assertJsonPath('reason', 'unknown_brand');
        Storefront::current()->update(['is_live' => false]);
        $this->api('GET')->assertNotFound()->assertJsonPath('reason', 'store_closed');
    }

    public function test_staff_and_customers_never_share_a_sign_in(): void
    {
        $customer = $this->register();
        foreach (['/api/v1/pos/bundle', '/api/v1/kitchen/orders'] as $path) {
            $this->getJson($path, ['Authorization' => "Bearer {$customer}"])->assertUnauthorized();
        }
        $staff = $this->postJson('/api/v1/login', ['app' => 'pos', 'brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => '22222222-2222-4222-8222-222222222222', 'device_name' => 'Till'])->assertCreated()->json('token');
        $this->api('GET', '/account', [], $staff)->assertUnauthorized();
        $this->api('POST', '/account/login', ['email' => $this->admin->email, 'password' => 'password'])->assertJsonValidationErrors('email');
    }

    public function test_guessing_is_stopped_without_blocking_the_rest_of_the_app(): void
    {
        $this->register();
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/account/login', ['email' => 'sam@example.com', 'password' => "guess-{$i}"])->assertUnprocessable();
        }
        $this->api('POST', '/account/login', self::SAM)->assertUnprocessable();
        for ($i = 0; $i < 16; $i++) {
            $last = $this->api('POST', '/promo', ['code' => "TRY{$i}"]);
        }
        $last->assertTooManyRequests();
        for ($i = 0; $i < 6; $i++) {
            $last = $this->api('POST', '/account/forgot', ['email' => 'sam@example.com']);
        }
        $last->assertTooManyRequests();
        $this->api('GET')->assertOk();
        $this->order($this->basket())->assertOk();
    }

    public function test_the_demo_keeps_its_shared_account(): void
    {
        $this->tenant->update(['is_demo' => true]);
        $token = $this->register(['email' => 'mia@example.com']);
        $this->api('POST', '/account/password', ['current_password' => 'burgers-please', 'password' => 'fresh-password'], $token)->assertJsonValidationErrors('password');
        $this->api('POST', '/account/delete', ['current_password' => 'burgers-please'], $token)->assertUnprocessable();
        $this->api('POST', '/account/forgot', ['email' => 'mia@example.com'])->assertOk()->assertSee('demo sends no emails');
        $this->api('GET', '/account', [], $token)->assertOk();
    }

    public function test_a_meal_lists_how_many_of_each_dish_one_meal_has(): void
    {
        $part = fn (string $name, int $quantity, array $extras = []) => ['name' => $name, 'quantity' => $quantity, 'modifiers' => array_map(fn (string $extra) => ['name' => $extra], $extras)];
        $line = ['quantity' => 2, 'modifiers' => [], 'components' => [$part('Burger', 4), $part('Burger', 2), $part('Burger', 2, ['Cheese']), $part('Fries', 2)]];

        $this->assertSame(['3 x Burger', 'Burger (Cheese)', 'Fries'], TrackedOrder::extras($line));
        $this->assertSame(['Large'], TrackedOrder::extras(['quantity' => 1, 'modifiers' => [['name' => 'Large']], 'components' => []]));
    }
}
