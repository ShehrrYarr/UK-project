<?php

namespace Tests\Feature;

use App\Enums\PurchaseStatus;
use App\Enums\TransferStatus;
use App\Enums\UserRole;
use App\Mail\OrderUpdate;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Ingredient;
use App\Models\Integration;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlannedShift;
use App\Models\PurchaseItem;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Models\StaffTask;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Storefront;
use App\Models\StripeAccount;
use App\Models\Tenant;
use App\Models\Till;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Payments\GatewayFactory;
use App\Payments\SimulatedGateway;
use App\Services\DemoBrand;
use App\Services\TenantProvisioner;
use App\Support\DemoLogins;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class DemoTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    /** The brand, its shops and staff, without the days of past orders. */
    private function demo(): Tenant
    {
        $tenant = app(TenantProvisioner::class)->create(['name' => 'Burger Craft UK', 'slug' => DemoBrand::SLUG, 'is_active' => true, 'is_demo' => true],
            ['name' => 'Olivia Owner', 'email' => DemoLogins::ALL['owner']['email'], 'password' => DemoLogins::PASSWORD]);
        $this->context()->runAs($tenant, function () {
            $shop = Shop::create(['name' => 'Camden', 'code' => 'CAM']);
            foreach (['manager' => UserRole::ShopAdmin, 'cashier' => UserRole::Cashier, 'kitchen' => UserRole::Kitchen, 'driver' => UserRole::Driver, 'staff' => UserRole::Staff] as $role => $as) {
                $user = new User(['name' => ucfirst($role), 'email' => DemoLogins::ALL[$role]['email'], 'password' => DemoLogins::PASSWORD, 'is_active' => true]);
                $user->role = $as;
                $user->save();
                $user->assignToShop($shop);
            }
            $storefront = Storefront::current();
            $storefront->update(['is_live' => true]);
            $storefront->publish();
            Customer::create(['name' => 'Mia', 'phone' => '07700 900201', 'email' => DemoLogins::ALL['customer']['email'], 'password' => DemoLogins::PASSWORD]);
        });

        return $tenant;
    }

    private function real(): Tenant
    {
        return app(TenantProvisioner::class)->create(['name' => 'Grill House', 'slug' => 'grill-house', 'is_active' => true],
            ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password']);
    }

    public function test_front_page_lists_every_demo_login_but_never_the_platform_owner(): void
    {
        $this->context()->withoutTenant(fn () => $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']));
        config(['services.whatsapp.number' => '+44 7700 900123']);
        $this->get('/')->assertOk()->assertSee('being set up')->assertDontSee('id="guide"', false);

        $this->demo();
        $page = $this->get('/')->assertOk()->assertSee('https://wa.me/447700900123?text=Hello', false)->assertSee('class="whatsapp"', false);
        foreach (DemoLogins::ALL as $role => $login) {
            $page->assertSee(str_replace('@', '<wbr>@', $login['email']), false)->assertSee(route('demo.login', ['role' => $role]));
        }
        $page->assertSee('id="team"', false)->assertSee('NFC sticker')->assertSee('Plan a shift');
        foreach (['till' => 'Fryline POS', 'kiosk' => 'Fryline Kiosk', 'tv' => 'Fryline TV Menu', 'app' => 'its own Android app'] as $section => $text) {
            $page->assertSee("id=\"{$section}\"", false)->assertSee($text);
        }
        $page->assertDontSee('SECOND_')->assertDontSee('landing/till.webp')->assertDontSee('landing/offline.webp');
        preg_match_all('~assets/images/landing/([\w-]+\.\w+)~', $page->getContent(), $pictures);
        foreach (array_unique($pictures[1]) as $picture) {
            $this->assertFileExists(public_path("assets/images/landing/{$picture}"));
        }
        $page->assertDontSee('god@example.com')->assertDontSee('/god')->assertDontSee('GOD');

        config(['services.whatsapp.number' => null]);
        $this->get('/')->assertOk()->assertDontSee('wa.me');
    }

    public function test_one_click_opens_each_role_where_it_works(): void
    {
        $tenant = $this->demo();
        foreach (['owner' => 'dashboard', 'manager' => '/dashboard', 'cashier' => '/pos', 'kitchen' => '/kitchen', 'driver' => '/deliveries', 'staff' => '/my-app'] as $role => $ends) {
            $this->post("/demo/{$role}")->assertRedirect("/{$tenant->slug}/home");
            $this->assertSame(DemoLogins::ALL[$role]['email'], Auth::guard('web')->user()->email);
            $this->followingRedirects()->get("/{$tenant->slug}/home")->assertOk();
            $this->assertStringEndsWith($ends, url()->current());
        }
        $this->post('/demo/customer')->assertRedirectContains("/{$tenant->slug}/menu/");
        $this->assertSame('mia@example.com', Auth::guard('customer')->user()->email);

        $this->post('/demo/god')->assertNotFound();
        $this->post('/demo/manager-manchester')->assertRedirect(url('/').'#demo')->assertSessionHas('demo-problem');
        $tenant->update(['is_active' => false]);
        $this->post('/demo/owner')->assertNotFound();
    }

    public function test_one_click_never_opens_a_real_brand(): void
    {
        $real = $this->real();
        $this->context()->runAs($real, fn () => User::first()->update(['email' => DemoLogins::ALL['owner']['email']]));
        $this->post('/demo/owner')->assertNotFound();
        $this->assertGuest('web');
    }

    public function test_visitors_cannot_change_a_shared_login_but_can_try_everything_else(): void
    {
        $tenant = $this->demo();
        $this->context()->set($tenant);
        [$owner, $cashier] = [DemoLogins::find('owner'), DemoLogins::find('cashier')];
        $shop = Shop::sole();
        $this->actingAs($owner, 'web');
        $form = ['name' => 'New name', 'email' => $cashier->email, 'role' => 'cashier', 'shops' => [$shop->id], 'password' => '', 'pin' => '', 'is_active' => true];

        foreach ([['password' => 'another-password'], ['email' => 'x@example.com'], ['is_active' => false], ['pin' => '4321'], ['role' => 'kitchen']] as $change) {
            Volt::test('tenant.staff')->call('edit', $cashier->id)->set('form', array_merge($form, ['pin' => '1234'], $change))->call('save')->assertHasErrors('form.email');
        }
        $this->assertTrue(password_verify('password', $cashier->fresh()->password));
        $cashier->fresh()->update(['name' => 'New name']);
        $this->assertSame('New name', $cashier->fresh()->name);

        // Someone they add themselves is theirs to change.
        Volt::test('tenant.staff')->call('edit')->set('form', array_merge($form, ['email' => 'new@example.com', 'password' => 'first-password', 'pin' => '1234']))->call('save')->assertHasNoErrors();
        $new = User::firstWhere('email', 'new@example.com');
        $new->update(['password' => 'second-password']);
        $this->assertTrue(password_verify('second-password', $new->fresh()->password));

        // The same email at a real brand is an ordinary login.
        $real = $this->real();
        $this->context()->runAs($real, function () use ($owner) {
            $user = User::first();
            $user->update(['email' => $owner->email]);
            $user->update(['password' => 'changed-password']);
            $this->assertTrue(password_verify('changed-password', $user->fresh()->password));
        });
    }

    public function test_the_shared_customer_keeps_its_email_password_and_account(): void
    {
        $tenant = $this->demo();
        $this->post('/demo/customer');
        $url = "/{$tenant->slug}/account";
        $this->post("{$url}/password", ['current_password' => 'password', 'password' => 'another-password', 'password_confirmation' => 'another-password'])->assertSessionHasErrorsIn('password', 'password');
        $this->post("{$url}/details", ['name' => 'Mia', 'phone' => '07700 900201', 'email' => 'other@example.com', 'current_password' => 'password'])->assertSessionHasErrorsIn('details', 'email');
        $this->post("{$url}/delete", ['current_password' => 'password'])->assertSessionHasErrorsIn('delete', 'current_password');
        $this->context()->runAs($tenant, function () {
            $mia = Customer::sole();
            $this->assertSame('mia@example.com', $mia->email);
            $this->assertTrue(password_verify('password', $mia->password));
        });
    }

    public function test_the_demo_uses_pretend_services_on_a_live_server_and_real_brands_do_not(): void
    {
        $demo = $this->demo();
        $real = $this->real();
        $this->app['env'] = 'production';
        $gateway = fn (Tenant $tenant) => $this->context()->runAs($tenant, fn () => app(GatewayFactory::class)->forShop(Shop::first() ?? new Shop));
        $this->assertInstanceOf(SimulatedGateway::class, $gateway($demo));
        $this->assertNull($gateway($real));
        $this->withoutMiddleware(ValidateCsrfToken::class)->post("/{$real->slug}/order/".str_repeat('a', 40).'/test-payment')->assertNotFound();

        // Not even live keys that got in some other way are used for the demo.
        $this->context()->runAs($demo, function () {
            $shop = Shop::firstOrFail();
            $shop->update(['stripe_account_id' => StripeAccount::create(['name' => 'Main', 'credentials' => ['public_key' => 'pk_live_x', 'secret_key' => 'sk_live_x']])->id]);
            $this->assertNull(app(GatewayFactory::class)->forShop($shop));
            $shop->update(['stripe_account_id' => null]);
            StripeAccount::query()->delete();
        });

        $this->context()->set($demo);
        $this->actingAs(DemoLogins::find('owner'), 'web');
        Volt::test('tenant.connections')->call('save', 'twilio')->assertDispatched('toast', type: 'info');
        $this->assertSame(0, Integration::count());
    }

    public function test_the_demo_takes_stripe_test_keys_but_never_live_ones(): void
    {
        $demo = $this->demo();
        $this->app['env'] = 'production';
        $this->context()->set($demo);
        $this->actingAs(DemoLogins::find('owner'), 'web');
        Http::fake(['https://api.stripe.com/*' => Http::response(['data' => []])]);
        $form = fn (string $mode) => ['name' => 'Main', 'public_key' => "pk_{$mode}_abc", 'secret_key' => "sk_{$mode}_abc", 'webhook_secret' => ''];

        $page = Volt::test('tenant.stripe-accounts')->assertSee('only takes Stripe test keys')->set('use', 'some')->set('form', $form('live'))->call('save')->assertHasErrors('form.secret_key');
        Http::assertNothingSent();
        $page->set('form', $form('test'))->call('save')->assertHasNoErrors();
        $account = StripeAccount::sole();

        // One branch with the account and one without: only the first takes cards.
        [$with, $without] = [Shop::firstOrFail(), Shop::create(['name' => 'Leeds', 'code' => 'LDS'])];
        $page->set("branches.{$with->id}", (string) $account->id)->call('saveBranches')->assertHasNoErrors();
        $this->assertSame('pk_test_abc', app(GatewayFactory::class)->forShop($with->refresh())->publicKey());
        $this->assertNull(app(GatewayFactory::class)->forShop($without->refresh()));

        // Live keys cannot take the place of test keys either.
        $page->call('edit', $account->id)->set('form', $form('live'))->call('save')->assertHasErrors('form.secret_key');
        $this->assertSame('sk_test_abc', $account->refresh()->credentials['secret_key']);
    }

    public function test_the_next_visitor_can_take_over_a_till_in_the_demo_only(): void
    {
        foreach ([[$this->demo(), 200], [$this->real(), 409]] as [$tenant, $status]) {
            [$shop, $till, $owner] = $this->context()->runAs($tenant, function () {
                $shop = Shop::first() ?? Shop::create(['name' => 'Leeds', 'code' => 'LDS']);

                return [$shop, Till::create(['shop_id' => $shop->id, 'name' => 'Front', 'code' => 'T1', 'device_id' => (string) Str::uuid()]), User::where('role', UserRole::SuperAdmin)->sole()];
            });
            $this->actingAs($owner, 'web')->postJson("/{$tenant->slug}/shops/{$shop->id}/pos/till", ['till_id' => $till->id, 'device_id' => (string) Str::uuid()])->assertStatus($status);
        }
    }

    public function test_reset_restores_the_demo_and_leaves_other_brands_alone(): void
    {
        Mail::fake();
        $real = $this->real();
        $this->context()->runAs($real, fn () => Shop::create(['name' => 'Leeds', 'code' => 'LDS']));
        $rows = function () use ($real) {
            $tables = DB::select("select table_name as name from information_schema.columns where table_schema = database() and column_name = 'tenant_id'");

            return collect($tables)->mapWithKeys(fn ($t) => [$t->name => DB::table($t->name)->where('tenant_id', $real->id)->get()->toJson()])->all();
        };
        $before = $rows();

        // Set up as on a live server, from the button in GOD Mode.
        $this->app['env'] = 'production';
        $god = $this->context()->withoutTenant(fn () => $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']));
        $this->actingAs($god, 'god');
        $this->context()->bypass();
        Volt::test('god.tenants')->assertSee('Set up demo brand')->call('resetDemo')->assertDispatched('toast', message: 'The demo is ready.')->assertSee('Reset demo');
        $first = Tenant::where('is_demo', true)->sole();
        $sold = $this->context()->runAs($first, function () {
            foreach (array_keys(DemoLogins::ALL) as $role) {
                $this->assertNotNull(DemoLogins::find($role), $role);
            }
            $mia = DemoLogins::find('customer');
            $this->assertGreaterThan(1, $mia->orders()->count()); // her page lists several orders
            $this->assertSame('NW1 8AB', $mia->addresses()->sole()->postcode); // the guide's postcode
            foreach (DemoLogins::ALL as $login) {
                $this->assertTrue($login['pin'] === null || password_verify($login['pin'], User::firstWhere('email', $login['email'])->pin_code));
            }
            $this->assertTrue(Attendance::whereNotNull('approved_at')->exists() && PlannedShift::exists() && StaffTask::exists());
            $this->assertEverythingIsConnected();
            MenuItem::query()->update(['name' => 'Broken by a visitor']);

            return Order::count();
        });

        $this->app['env'] = 'testing'; // for the form token
        $this->post('/demo/customer');
        $this->get('/burger-craft-uk/account')->assertOk()->assertSee('Mia Turner');

        $this->artisan('usfms:demo')->expectsConfirmation('Everything visitors changed in the demo brand is lost. Continue?', 'yes')->assertSuccessful();
        $second = Tenant::where('is_demo', true)->sole();
        $this->assertNotSame($first->id, $second->id);
        $this->context()->runAs($second, function () use ($sold) {
            $this->assertSame(0, MenuItem::where('name', 'Broken by a visitor')->count());
            $this->assertSame($sold, Order::count());
        });
        $this->assertSame(0, DB::table('orders')->where('tenant_id', $first->id)->count());
        $this->assertSame($before, $rows());
        Mail::assertNotSent(OrderUpdate::class);
    }

    /** What a visitor sees on one screen has to agree with the others. */
    private function assertEverythingIsConnected(): void
    {
        $shops = Shop::orderBy('id')->get();
        foreach ($shops as $shop) {
            $items = MenuItem::with('recipes')->where('shop_id', $shop->id)->get();
            $this->assertGreaterThanOrEqual(50, $items->where('type', 'item')->count());
            $this->assertSame([], $items->whereNull('image_path')->pluck('name')->all(), 'Without a photo');
            $sold = OrderItem::where('shop_id', $shop->id)->distinct()->pluck('menu_item_id');
            $this->assertSame([], $items->whereNotIn('id', $sold)->pluck('name')->all(), "Never sold in {$shop->name}");
        }

        // Stock is what the history says, in the shops and in the warehouse, and nothing went below zero.
        $history = StockMovement::groupBy('shop_id', 'ingredient_id')->selectRaw('shop_id, ingredient_id, sum(quantity_change) as total')->toBase()->get()
            ->mapWithKeys(fn ($row) => ["{$row->shop_id}-{$row->ingredient_id}" => (float) $row->total]);
        $stocks = ShopStock::all()->concat(WarehouseStock::all());
        $this->assertSame($history->count(), $stocks->count());
        foreach ($stocks as $stock) {
            $this->assertSame((float) $stock->quantity, $history[($stock instanceof ShopStock ? $stock->shop_id : '')."-{$stock->ingredient_id}"]);
            $this->assertGreaterThanOrEqual(0, (float) $stock->quantity);
        }
        // Movements were recorded in the order they happened, so each page of the history reads correctly.
        $times = StockMovement::whereNotNull('shop_id')->orderBy('id')->pluck('created_at')->map->timestamp->all();
        $this->assertSame(collect($times)->sort()->values()->all(), $times);

        // Every ingredient was bought from a supplier, and what ran low has been asked for.
        $bought = PurchaseItem::whereHas('purchase', fn ($query) => $query->where('status', PurchaseStatus::Received))->distinct()->pluck('ingredient_id');
        $this->assertSame([], Ingredient::whereNotIn('id', $bought)->pluck('name')->all());
        $low = fn (Collection $stocks) => $stocks->load('ingredient')->filter(fn ($stock) => $stock->quantity <= $stock->ingredient->low_stock_threshold)->pluck('ingredient_id')->sort()->values()->all();
        foreach ([TransferStatus::Dispatched, TransferStatus::Pending] as $i => $status) {
            $transfer = StockTransfer::with('items')->where('status', $status)->sole();
            $this->assertSame($shops[$i]->id, $transfer->shop_id);
            $this->assertNotEmpty($transfer->items);
            $this->assertSame($low(ShopStock::where('shop_id', $transfer->shop_id)->get()), $transfer->items->pluck('ingredient_id')->sort()->values()->all());
        }
        foreach ($transfer->items as $line) { // Manchester's request can be approved as it stands
            $this->assertGreaterThanOrEqual((float) $line->quantity, (float) WarehouseStock::where('ingredient_id', $line->ingredient_id)->value('quantity'));
        }
        $ordered = PurchaseItem::whereHas('purchase', fn ($query) => $query->where('status', PurchaseStatus::Draft))->pluck('ingredient_id')->sort()->values()->all();
        $this->assertNotEmpty($ordered);
        $this->assertSame($low(WarehouseStock::all()), $ordered);
    }

    public function test_reset_keeps_the_old_demo_when_it_fails_and_never_replaces_a_real_brand(): void
    {
        $demo = $this->demo();
        $this->app->bind(DemoSeeder::class, fn () => throw new \RuntimeException('Seeding failed'));
        try {
            app(DemoBrand::class)->reset();
            $this->fail('The failure was hidden.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Seeding failed', $e->getMessage());
        }
        $this->context()->runAs($demo, fn () => $this->assertSame(6, User::count()));

        $demo->update(['is_demo' => false]);
        $this->artisan('usfms:demo')->expectsOutputToContain('real brand already uses')->assertFailed();
        $this->assertTrue($demo->fresh()->exists);
    }
}
