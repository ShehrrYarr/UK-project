<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Device;
use App\Models\MenuItem;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\ServiceFee;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\Storefront;
use App\Models\TaxRate;
use App\Models\TvPoster;
use App\Models\TvScreen;
use App\Services\MenuCatalog;
use App\Services\MenuCopier;
use App\Services\OrderPricer;
use App\Services\TvMenu;
use App\Support\ShopPulse;
use App\Support\TvPairing;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** The TVs that show a shop's menu: connecting them, what they get, and the "TV menus" page. */
class TvMenuTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private TvScreen $screen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
        $this->screen = TvScreen::create(['name' => 'Left', 'playlist' => ["category:{$this->burger->category_id}"]])->refresh();
    }

    /** A request from a TV: no session, only a token. */
    private function api(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null, 'shop' => null]);
        $response = $this->json($method, "/api/v1{$path}", $data, $token === null ? [] : ['Authorization' => "Bearer {$token}", 'X-App-Version' => '1.0.0']);
        URL::defaults(['tenant_slug' => 'grill-house']);
        $this->context()->set($this->tenant, $this->shop);

        return $response;
    }

    private function connected(?TvScreen $screen = null): string
    {
        $pair = $this->api('POST', '/tv/pair', ['name' => 'Chromecast'])->assertCreated()->json();
        TvPairing::connect($pair['code'], $screen ?? $this->screen, $this->admin);

        return $pair['token'];
    }

    private function menu(string $token): array
    {
        return $this->api('GET', '/tv/menu', [], $token)->assertOk()->json('menu');
    }

    /** @return array<string, mixed> the first dish of the first page */
    private function dish(): array
    {
        return app(TvMenu::class)->forScreen($this->shop->refresh(), $this->screen->refresh())['slides'][0]['items'][0];
    }

    private function page(array $parameters = []): Testable
    {
        $this->context()->set($this->tenant, $this->shop);
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $this->shop->id]);
        $this->actingAs($this->admin);

        return Volt::test('shop.tv', $parameters);
    }

    private function pulse(?int $shopId = null): string
    {
        return Storage::disk('public')->get(preg_replace('#^.*/storage/#', '', ShopPulse::menuUrl($shopId ?? $this->shop->id)));
    }

    public function test_a_tv_works_only_after_a_manager_entered_its_code(): void
    {
        $pair = $this->api('POST', '/tv/pair', ['name' => 'Chromecast'])->assertCreated()->assertJsonPath('minutes', 15)->json();
        $this->assertMatchesRegularExpression('/^[ACDEFGHJKMNPQRTUVWXY34679]{6}$/', $pair['code']);
        $this->assertStringContainsString('<svg', $pair['qr']);
        $this->api('GET', '/tv/menu')->assertUnauthorized();
        $this->api('GET', '/tv/menu', [], $pair['token'])->assertUnauthorized()->assertJsonPath('reason', 'signed_out');

        $this->page()->call('askCode', $this->screen->id)->assertDispatched('open-modal')->set('code', 'WRONG1')->call('connect')->assertHasErrors('code')
            ->set('code', strtolower(substr($pair['code'], 0, 3)).' '.substr($pair['code'], 3))->call('connect')->assertHasNoErrors()->assertSee('Chromecast');
        $this->api('GET', '/tv/menu', [], $pair['token'])->assertOk()->assertJsonPath('menu.shop', $this->shop->name)->assertJsonPath('menu.screen', 'Left')
            ->assertJsonPath('menu.brand.name', $this->tenant->name)->assertJsonPath('menu.slides.0.items.0.name', 'Burger');

        // A code works once, and only for a quarter of an hour.
        $this->page()->call('askCode', $this->screen->id)->set('code', $pair['code'])->call('connect')->assertHasErrors('code');
        $late = $this->api('POST', '/tv/pair')->json('code');
        $this->travel(16)->minutes();
        $this->page()->call('askCode', $this->screen->id)->set('code', $late)->call('connect')->assertHasErrors('code');
        $this->assertSame(1, Device::count());
    }

    public function test_guessing_codes_is_slowed_down(): void
    {
        $page = $this->page()->call('askCode', $this->screen->id);
        for ($i = 0; $i < 10; $i++) {
            $page->set('code', "AAAAA{$i}")->call('connect')->assertHasErrors('code');
        }
        $code = $this->api('POST', '/tv/pair')->json('code');
        $this->actingAs($this->admin);
        $page->set('code', $code)->call('connect')->assertSee('Too many tries');
        $this->assertSame(0, Device::count());
    }

    public function test_a_tv_can_only_read_the_menu_of_its_own_shop(): void
    {
        $token = $this->connected();
        foreach ([['GET', '/pos/bundle'], ['GET', '/pos/orders'], ['GET', '/kitchen/orders'], ['GET', '/kitchen/shops']] as [$method, $path]) {
            $this->api($method, $path, [], $token)->assertForbidden()->assertJsonPath('reason', 'wrong_app');
        }
        // It cannot sign in with a password either, and a kitchen screen cannot act as a TV.
        $login = ['brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => '44444444-4444-4444-8444-444444444444', 'device_name' => 'x'];
        $this->api('POST', '/login', $login + ['app' => 'tv'])->assertUnprocessable();
        $kitchen = $this->api('POST', '/login', $login + ['app' => 'kitchen'])->assertCreated()->json('token');
        $this->api('GET', '/tv/menu', [], $kitchen)->assertForbidden()->assertJsonPath('reason', 'wrong_app');

        $body = $this->api('GET', '/tv/menu?shop_id=999', [], $token)->assertOk()->getContent();
        foreach (['email', 'phone', 'stock', 'cost', 'recipe', 'ingredient_id', $this->admin->name] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    public function test_the_manager_cannot_use_the_tvs_of_another_shop_or_brand(): void
    {
        $this->context()->set($this->tenant);
        $other = $this->makeShop('MAN');
        $theirs = $this->context()->runAs($this->tenant, fn () => TvScreen::create(['name' => 'Theirs', 'playlist' => ['liked']]), $other);
        $device = $this->context()->runAs($this->tenant, fn () => TvPairing::connect(TvPairing::start('Their TV')['code'], $theirs, $this->admin), $other);
        $rival = $this->context()->withoutTenant(fn () => $this->makeTenant('rival'));
        $rivalScreen = $this->context()->runAs($rival, fn () => TvScreen::create(['shop_id' => $this->makeShop('RIV')->id, 'name' => 'Rival', 'playlist' => ['liked']]));

        $url = "/grill-house/shops/{$this->shop->id}/tv";
        $this->actingAs($this->admin)->get("{$url}/{$this->screen->id}/preview")->assertOk()->assertSee('Burger');
        $this->get("{$url}/{$theirs->id}/preview")->assertNotFound();
        $this->get("/grill-house/shops/{$other->id}/tv/{$theirs->id}/preview")->assertForbidden();
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->shop))->get($url)->assertForbidden();
        $this->get("{$url}/{$this->screen->id}/preview")->assertForbidden();

        $this->page()->assertSee('Left')->assertDontSee('Theirs')->assertDontSee('Rival');
        foreach ([['edit', $theirs->id], ['delete', $theirs->id], ['askCode', $rivalScreen->id], ['disconnect', $device->id]] as [$action, $id]) {
            try {
                $this->page()->call($action, $id);
                $this->fail("{$action} reached another shop.");
            } catch (ModelNotFoundException) {
                $this->assertNull($device->refresh()->revoked_at);
            }
        }
    }

    public function test_prices_are_the_tills_and_include_vat(): void
    {
        $this->assertSame([600, 550, false], [$this->dish()['eat_in'], $this->dish()['takeaway'], $this->dish()['from']]);
        $this->burger->update(['price_takeaway' => '5.55', 'price_online' => '9.99']);
        $this->assertSame(555, $this->dish()['takeaway'], 'The online price is only for the website.');

        $this->shop->update(['prices_include_vat' => false]);
        $till = app(OrderPricer::class)->price(app(MenuCatalog::class)->build($this->shop), ['order_type' => 'takeaway', 'items' => [['item_id' => $this->burger->id, 'quantity' => 1]]])['total'];
        $this->assertSame([666, 720], [$this->dish()['takeaway'], $this->dish()['eat_in']]);
        $this->assertSame($till, $this->dish()['takeaway']);
    }

    public function test_a_choice_that_must_be_made_is_part_of_the_price(): void
    {
        $size = ModifierGroup::create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1]);
        foreach (['Large' => '2.00', 'Regular' => '0.50'] as $name => $price) {
            Modifier::create(['modifier_group_id' => $size->id, 'name' => $name, 'price' => $price, 'action' => 'add']);
        }
        $this->burger->modifierGroups()->attach($size->id, ['tenant_id' => $this->tenant->id, 'shop_id' => $this->shop->id, 'sort_order' => 0]);
        $this->assertSame([600, true], [$this->dish()['takeaway'], $this->dish()['from']]);
    }

    public function test_a_meal_costs_what_the_till_charges_with_mixed_vat(): void
    {
        $zero = TaxRate::create(['name' => 'Zero', 'rate' => '0']);
        $water = $this->makeMenuItem($this->shop, 'Water', [], ['price_eat_in' => '6.00', 'price_takeaway' => '5.50', 'tax_rate_id' => $zero->id]);
        $meals = Category::create(['name' => 'Meals']);
        $meal = $this->makeMenuItem($this->shop, 'Burger Meal', [], ['type' => 'combo', 'category_id' => $meals->id, 'price_takeaway' => '10.00', 'price_eat_in' => '10.00']);
        foreach ([$this->burger, $water] as $i => $dish) {
            $meal->comboSlots()->create(['name' => "Part {$i}", 'quantity' => 1, 'sort_order' => $i])->options()->create(['menu_item_id' => $dish->id, 'upcharge' => '0', 'is_default' => true]);
        }
        $this->screen->update(['playlist' => ["category:{$meals->id}"]]);
        $this->assertSame([1000, 1000], [$this->dish()['eat_in'], $this->dish()['takeaway']]);
        $this->shop->update(['prices_include_vat' => false]);
        $this->assertSame(1100, $this->dish()['takeaway'], 'Half of it has 20% VAT.');

        // With one part off sale the till cannot sell it.
        $water->update(['is_active' => false]);
        $this->assertTrue($this->dish()['sold_out']);
        $this->assertNull($this->dish()['takeaway']);
    }

    public function test_sold_out_switched_off_and_hidden_dishes(): void
    {
        ShopStock::sole()->update(['quantity' => '50']); // a burger needs 100
        $this->assertFalse($this->dish()['sold_out'], 'This shop sells on when the stock says zero.');
        $token = $this->connected();
        $this->assertSame(300, $this->api('GET', '/tv/menu', [], $token)->json('check'));
        $this->shop->update(['block_out_of_stock' => true]);
        $this->assertTrue($this->dish()['sold_out']);
        $this->assertSame(60, $this->api('GET', '/tv/menu', [], $token)->json('check'));

        $this->burger->update(['is_active' => false]);
        $this->assertSame([], $this->menu($token)['slides']);
        $this->burger->update(['is_active' => true, 'is_on_tv' => false]);
        $this->assertSame([], $this->menu($token)['slides']);
        // "Hidden online" is about the website only.
        $this->burger->update(['is_on_tv' => true, 'is_online' => false]);
        $this->assertCount(1, $this->menu($token)['slides']);
        Category::sole()->update(['is_active' => false]);
        $this->assertSame([], $this->menu($token)['slides']);
    }

    public function test_the_tv_shows_its_own_list_in_order(): void
    {
        $wrap = $this->makeMenuItem($this->shop, 'Wrap', [], ['liked_rank' => 0]);
        $this->burger->update(['liked_rank' => 1]);
        $drinks = Category::create(['name' => 'Drinks']);
        $this->makeMenuItem($this->shop, 'Cola', [], ['category_id' => $drinks->id]);
        $poster = TvPoster::create(['name' => 'Summer', 'image_path' => 'tv/1/a.jpg', 'seconds' => 7]);
        $this->screen->update(['turn' => 90, 'seconds' => 20, 'playlist' => ['liked', "poster:{$poster->id}", 'featured', "category:{$drinks->id}", 'category:99999', 'poster:99999', 'nonsense']]);
        Storefront::current()->update(['content' => ['brand_color' => '#112233']]);
        Storefront::current()->publish();

        $menu = $this->menu($this->connected());
        $this->assertSame([90, 20, '#112233', '#ffffff'], [$menu['turn'], $menu['seconds'], $menu['colours']['brand'], $menu['colours']['on_brand']]);
        $this->assertSame(['Most liked', 'Summer', 'Drinks'], array_column($menu['slides'], 'title'));
        $this->assertSame([$wrap->name, 'Burger'], array_column($menu['slides'][0]['items'], 'name'));
        $this->assertSame(['poster', 7], [$menu['slides'][1]['type'], $menu['slides'][1]['seconds']]);
        $this->assertStringEndsWith('/storage/tv/1/a.jpg', $menu['slides'][1]['image']);
    }

    public function test_allergy_message_and_charges_nobody_can_avoid(): void
    {
        ServiceFee::create(['name' => 'Service charge', 'type' => 'percent', 'value' => '12.5', 'applies_to' => 'eat_in', 'is_automatic' => true, 'is_active' => true]);
        ServiceFee::create(['name' => 'Bag', 'type' => 'fixed', 'value' => '0.10', 'applies_to' => 'takeaway', 'is_automatic' => true, 'is_active' => true]);
        ServiceFee::create(['name' => 'Gift wrap', 'type' => 'fixed', 'value' => '1.00', 'applies_to' => 'both', 'is_automatic' => false, 'is_active' => true]);
        $menu = app(TvMenu::class)->forScreen($this->shop, $this->screen);
        $this->assertStringContainsString('allergy', $menu['allergy']);
        $this->assertSame(['Service charge: 12.5% is added to Eat In orders.', 'Bag: £0.10 is added to Takeaway orders.'], $menu['fees']);
        $this->assertSame([600, 550], [$menu['slides'][0]['items'][0]['eat_in'], $menu['slides'][0]['items'][0]['takeaway']]);
        $this->shop->update(['prices_include_vat' => false]);
        $this->assertContains('Bag: £0.12 is added to Takeaway orders.', app(TvMenu::class)->forScreen($this->shop, $this->screen)['fees']);
    }

    public function test_an_unchanged_menu_is_not_sent_again(): void
    {
        $token = $this->connected();
        $hash = $this->api('GET', '/tv/menu', [], $token)->json('hash');
        $this->api('GET', "/tv/menu?hash={$hash}", [], $token)->assertOk()->assertJsonPath('menu', null)->assertJsonPath('hash', $hash);
        $this->burger->update(['price_takeaway' => '5.75']);
        $this->api('GET', "/tv/menu?hash={$hash}", [], $token)->assertJsonPath('menu.slides.0.items.0.takeaway', 575);
    }

    public function test_the_change_file_moves_with_everything_a_tv_shows(): void
    {
        $other = $this->context()->runAs($this->tenant, fn () => $this->makeShop('MAN'));
        $orders = Storage::disk('public')->get(str_replace('/storage/', '', ShopPulse::path($this->shop->id)));
        $changes = [
            'price' => fn () => $this->burger->update(['price_takeaway' => '5.75']),
            'category' => fn () => Category::sole()->update(['name' => 'Burgers']),
            'TV' => fn () => $this->screen->update(['seconds' => 30]),
            'poster' => fn () => TvPoster::create(['name' => 'A', 'image_path' => 'a.jpg']),
            'shop setting' => fn () => $this->shop->update(['prices_include_vat' => false]),
            'highlight' => fn () => Volt::test('shop.highlights')->call('add', 'liked', $this->burger->id),
            'deleted dish' => fn () => $this->burger->delete(),
        ];
        $this->actingAs($this->admin);
        $elsewhere = $this->pulse($other->id);
        foreach ($changes as $what => $change) {
            $before = $this->pulse();
            $this->assertSame($before, $this->pulse(), 'Looking must not change it.');
            $change();
            $this->assertNotSame($before, $this->pulse(), $what);
        }
        $this->assertSame($elsewhere, $this->pulse($other->id));
        $this->assertSame($orders, Storage::disk('public')->get(str_replace('/storage/', '', ShopPulse::path($this->shop->id))), 'The kitchen and tills are left alone.');

        // What all shops share reaches all of them.
        $this->context()->set($this->tenant);
        foreach (['logo' => fn () => $this->tenant->update(['logo_path' => 'logos/a.png']), 'VAT' => fn () => TaxRate::sole()->update(['rate' => '10']), 'colours' => fn () => Storefront::current()->publish()] as $what => $change) {
            $before = [$this->pulse(), $this->pulse($other->id)];
            $change();
            $this->assertNotSame($before[0], $this->pulse(), $what);
            $this->assertNotSame($before[1], $this->pulse($other->id), $what);
        }
    }

    public function test_the_change_file_waits_until_the_price_is_saved(): void
    {
        $before = $this->pulse();
        DB::transaction(function () use ($before) {
            $this->burger->update(['price_takeaway' => '5.75']);
            $this->assertSame($before, $this->pulse());
        });
        $this->assertNotSame($before, $this->pulse());
    }

    public function test_a_disconnected_tv_gets_nothing_more(): void
    {
        $token = $this->connected();
        $second = $this->connected();
        $device = Device::oldest('id')->first();
        $before = $this->pulse();
        $this->page()->call('disconnect', $device->id)->assertDispatched('toast');
        $this->assertNotSame($before, $this->pulse(), 'So that the TV notices within seconds.');
        $this->api('GET', '/tv/menu', [], $token)->assertUnauthorized()->assertJsonPath('reason', 'signed_out');
        $this->api('GET', '/tv/menu', [], $second)->assertOk();

        $this->page()->call('delete', $this->screen->id);
        $this->api('GET', '/tv/menu', [], $second)->assertUnauthorized();
        $this->assertSame(0, Device::signedIn()->count());
    }

    public function test_a_tv_stays_on_when_its_manager_leaves_but_not_when_the_shop_closes(): void
    {
        $token = $this->connected();
        $this->admin->update(['is_active' => false]);
        $this->admin->shops()->detach();
        $this->api('GET', '/tv/menu', [], $token)->assertOk();
        $this->shop->update(['is_active' => false]);
        $this->api('GET', '/tv/menu', [], $token)->assertForbidden()->assertJsonPath('reason', 'no_access');
        $this->shop->update(['is_active' => true]);
        $this->api('GET', '/tv/menu', [], $token)->assertOk();
        $this->tenant->update(['is_active' => false]);
        $this->api('GET', '/tv/menu', [], $token)->assertForbidden()->assertJsonPath('reason', 'suspended');
    }

    public function test_the_manager_makes_and_changes_a_tv(): void
    {
        $drinks = Category::create(['name' => 'Drinks']);
        $food = "category:{$this->burger->category_id}";
        $page = $this->page()->assertSee('Not on any TV: Drinks')->call('edit')->assertSet('form.name', 'TV 2')->call('save')->assertHasErrors('form.playlist')
            ->call('add', "category:{$drinks->id}")->call('add', $food)->call('add', $food)->call('add', 'category:99999')->call('move', 1, -1)
            ->set('form.turn', '90')->set('form.seconds', '15')->call('save')->assertHasNoErrors()->assertDontSee('Not on any TV');
        $made = TvScreen::latest('id')->first();
        $this->assertSame(['TV 2', 90, 15, [$food, "category:{$drinks->id}"], $this->shop->id], [$made->name, $made->turn, $made->seconds, $made->playlist, $made->shop_id]);
        $page->assertSet('connecting', $made->id);

        $page->call('edit', $made->id)->call('drop', 0)->set('form.seconds', '2')->call('save')->assertHasErrors('form.seconds')->set('form.seconds', '10')->set('form.turn', '45')->call('save')->assertHasErrors('form.turn')
            ->set('form.turn', '0')->call('save')->assertHasNoErrors();
        $this->assertSame(["category:{$drinks->id}"], $made->refresh()->playlist);
        $this->assertSame(2, TvScreen::count());
    }

    public function test_posters_and_hidden_dishes_on_the_page(): void
    {
        $page = $this->page()->set('poster.name', 'Summer')->call('savePoster')->assertHasErrors('picture')
            ->set('picture', UploadedFile::fake()->create('film.mp4', 100, 'video/mp4'))->call('savePoster')->assertHasErrors('picture')
            ->set('picture', UploadedFile::fake()->image('summer.jpg', 1920, 1080))->call('savePoster')->assertHasNoErrors()->assertSee('Summer');
        $poster = TvPoster::sole();
        Storage::disk('public')->assertExists($poster->image_path);
        $page->call('deletePoster', $poster->id);
        Storage::disk('public')->assertMissing($poster->image_path);
        $this->assertSame(0, TvPoster::count());

        $page->set('search', 'burg')->call('showOnTv', $this->burger->id, false)->assertSee('Show again');
        $this->assertFalse($this->burger->refresh()->is_on_tv);
        $page->call('showOnTv', $this->burger->id, true)->assertDontSee('Show again');
        Volt::test('shop.menu-item', ['item' => (string) $this->burger->id])->assertSet('form.is_on_tv', true)->set('form.is_on_tv', false)->call('save')->assertHasNoErrors();
        $this->assertFalse($this->burger->refresh()->is_on_tv);

        $this->context()->set($this->tenant);
        app(MenuCopier::class)->copy($this->shop, $copy = $this->makeShop('NEW'));
        $this->assertFalse(MenuItem::where('shop_id', $copy->id)->sole()->is_on_tv);
    }

    public function test_the_qr_code_leads_to_the_page_of_the_shop(): void
    {
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null, 'shop' => null]);
        $this->get('/tv/connect?code=ABC123')->assertOk()->assertSee('ABC123')->assertSee('Which brand');
        $this->get('/tv/connect?code=ABC123&brand=nobody')->assertOk()->assertSee('There is no brand with that name');
        $this->get('/tv/connect?code=ABC123&brand=https://example.co.uk/Grill-House/')->assertRedirect($this->tenant->address('tv-connect').'?code=ABC123');
        $this->get('/grill-house/tv-connect?code=ABC123')->assertRedirect('/grill-house/login');

        // After signing in they continue where the code was.
        Volt::test('tenant.login')->set('email', $this->admin->email)->set('password', 'password')->call('login')->assertRedirect(url('/grill-house/tv-connect?code=ABC123'));
        $this->get('/grill-house/tv-connect?code=ABC123')->assertRedirect(route('shop.tv', ['tenant_slug' => 'grill-house', 'shop' => $this->shop->id, 'code' => 'ABC123']));
        $this->context()->clear();
        $this->get('/tv/connect?code=ABC123')->assertRedirect($this->tenant->address('tv-connect').'?code=ABC123');

        $this->context()->set($this->tenant);
        $second = $this->makeShop('MAN');
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/grill-house/tv-connect?code=ABC123')->assertOk()->assertSee($second->name)->assertSee($this->shop->name);
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->shop))->get('/grill-house/tv-connect?code=ABC123')->assertForbidden();
    }

    public function test_the_tv_page_needs_no_session_and_works_on_a_brands_domain(): void
    {
        $answer = $this->get('/tv')->assertOk()->assertSee('tv.js')->assertSee('"menu":null', false);
        $this->assertSame([], $answer->headers->getCookies());
        $this->tenant->update(['domain' => 'grillhouse.example', 'domain_live' => true]);
        $this->get('http://grillhouse.example/tv')->assertOk()->assertSee('http:\/\/grillhouse.example', false);
        $this->assertFalse($this->tenant::isValidSlug('tv'));
    }

    public function test_a_shop_has_a_limit_of_tvs(): void
    {
        for ($i = 1; $i < TvScreen::MAX; $i++) {
            TvScreen::create(['name' => "TV {$i}", 'playlist' => ['liked']]);
        }
        $this->page()->call('edit')->assertDispatched('toast', type: 'error')->assertNotDispatched('open-modal');
        $this->assertInstanceOf(Shop::class, $this->shop);
    }
}
