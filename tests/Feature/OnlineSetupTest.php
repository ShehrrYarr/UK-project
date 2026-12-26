<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\PostcodeLookupFailed;
use App\Models\DeliveryArea;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DeliveryQuoter;
use App\Services\PostcodeLookup;
use App\Support\Distance;
use App\Support\Postcode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class OnlineSetupTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        Cache::flush();
        $this->tenant = $this->makeTenant('burgerking');
        $this->context()->set($this->tenant);
        $this->shop = $this->makeShop('CAM', ['latitude' => 51.5413, 'longitude' => -0.1434]);
        $this->admin = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        URL::defaults(['tenant_slug' => 'burgerking', 'shop' => $this->shop->id]);
    }

    private function fakePostcodes(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/postcodes/NW1%208AB' => Http::response(['result' => ['latitude' => 51.5413, 'longitude' => -0.1434]]),
            '*/postcodes/N1%209GU' => Http::response(['result' => ['latitude' => 51.5353, 'longitude' => -0.1217]]), // about 1 mile away
            '*/postcodes/M1%201AE' => Http::response(['result' => ['latitude' => 53.4808, 'longitude' => -2.2374]]),
            '*' => Http::response(['error' => 'Postcode not found'], 404),
        ]);
    }

    public function test_brand_domain_serves_the_brand_without_the_slug(): void
    {
        $this->tenant->update(['domain' => 'burgerking.com', 'domain_live' => true]);
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null]);

        $this->get('https://burgerking.com/login')->assertOk()->assertSee('Burgerking');
        $this->get('https://burgerking.com/dashboard')->assertRedirect('https://burgerking.com/login');
        $this->get('https://www.burgerking.com/login?x=1')->assertRedirect('https://burgerking.com/login?x=1');
        $this->get('https://burgerking.com/burgerking/login')->assertRedirect('https://burgerking.com/login');
        $this->get('https://burgerking.com/god/login')->assertNotFound();
        $this->get('https://burgerking.com/god/tenants')->assertNotFound();
    }

    public function test_links_on_the_brand_domain_leave_out_the_slug(): void
    {
        $this->tenant->update(['domain' => 'burgerking.com', 'domain_live' => true]);
        $page = $this->actingAs($this->admin)->get("https://burgerking.com/shops/{$this->shop->id}/dashboard")->assertOk();
        $page->assertSee("https://burgerking.com/shops/{$this->shop->id}/menu")->assertDontSee('burgerking.com/burgerking');
        $this->get("https://burgerking.com/shops/{$this->shop->id}/pos")->assertOk()->assertSee("\\/shops\\/{$this->shop->id}\\/pos", false);
    }

    public function test_platform_address_redirects_only_once_the_domain_is_live(): void
    {
        $this->tenant->update(['domain' => 'burgerking.com']);
        $this->get('http://localhost/burgerking/login')->assertOk();
        $this->tenant->update(['domain_live' => true]);
        $this->get('http://localhost/burgerking/login?a=b')->assertRedirect('https://burgerking.com/login?a=b');
        $this->get('http://localhost/burgerking')->assertRedirect('https://burgerking.com/');
        // The platform owner's impersonation session exists only on the platform.
        $this->withSession(['impersonating' => $this->tenant->id])->get('http://localhost/burgerking/login')->assertOk();
    }

    public function test_one_brands_domain_never_opens_another_brand(): void
    {
        $this->tenant->update(['domain' => 'burgerking.com', 'domain_live' => true]);
        $this->makeTenant('rival');
        $this->get('https://burgerking.com/rival/login')->assertNotFound();
        $this->get('https://unknown.example/burgerking/login')->assertRedirect('https://burgerking.com/login');
    }

    public function test_god_assigns_a_domain(): void
    {
        $god = $this->context()->withoutTenant(fn () => $this->makeUser(UserRole::God));
        $this->makeUser(UserRole::SuperAdmin);
        $this->makeTenant('rival')->update(['domain' => 'rival.co.uk']);
        $this->context()->bypass();
        $page = Volt::actingAs($god, 'god')->test('god.tenants')->call('edit', $this->tenant->id);
        $page->set('form.domain', 'rival.co.uk')->call('save')->assertHasErrors('form.domain');
        $page->set('form.domain', 'not a domain')->call('save')->assertHasErrors('form.domain');
        $page->set('form.domain', 'localhost')->call('save')->assertHasErrors('form.domain');
        $page->set('form.domain', '')->set('form.domain_live', true)->call('save')->assertHasErrors('form.domain_live');
        $page->set('form.domain', 'https://www.BurgerKing.com/')->call('save')->assertHasNoErrors();
        $this->assertSame('burgerking.com', $this->tenant->refresh()->domain);
    }

    public function test_a_plan_without_online_ordering_hides_it(): void
    {
        $page = "/burgerking/shops/{$this->shop->id}/online";
        $this->actingAs($this->admin)->get($page)->assertOk();
        $this->tenant->update(['plan_id' => Plan::create(['name' => 'Basic', 'online_ordering' => false])->id]);
        $this->get($page)->assertNotFound();
        $this->get("/burgerking/shops/{$this->shop->id}/dashboard")->assertOk()->assertDontSee('Online ordering');
    }

    public function test_postcodes_are_tidied_and_looked_up_once(): void
    {
        $this->assertSame('NW1 8AB', Postcode::normalise(' nw18ab '));
        $this->assertSame('M1 1AE', Postcode::normalise('m1-1ae'));
        $this->assertNull(Postcode::normalise('NW1'));
        $this->assertTrue(Postcode::isWithin('NW1 8AB', 'NW1'));
        $this->assertTrue(Postcode::isWithin('NW1 8AB', 'NW1 8'));
        $this->assertFalse(Postcode::isWithin('NW10 1AA', 'NW1'));
        $this->assertEqualsWithDelta(160, Distance::miles(51.5413, -0.1434, 53.4808, -2.2374), 2);

        $this->fakePostcodes();
        $lookup = app(PostcodeLookup::class);
        $this->assertSame(51.5413, $lookup->find('nw18ab')['lat']);
        $lookup->find('NW1 8AB');
        Http::assertSentCount(1);
        $this->assertNull($lookup->find('ZZ1 1ZZ'));
    }

    public function test_delivery_quote_by_distance_and_by_postcode(): void
    {
        $this->fakePostcodes();
        foreach ([['3', '2.50', '12'], ['0.5', '0', '0']] as [$miles, $fee, $minimum]) {
            DeliveryArea::create(['shop_id' => $this->shop->id, 'type' => 'distance', 'max_miles' => $miles, 'fee' => $fee, 'min_order' => $minimum]);
        }
        foreach ([['N1', '3'], ['N1 9', '1.99']] as [$postcode, $fee]) {
            DeliveryArea::create(['shop_id' => $this->shop->id, 'type' => 'postcode', 'postcode' => $postcode, 'fee' => $fee]);
        }
        $quoter = app(DeliveryQuoter::class);
        $this->assertSame(0, $quoter->quote($this->shop, 'NW1 8AB')['fee']);
        $far = $quoter->quote($this->shop, 'N1 9GU');
        $this->assertSame([250, 1200], [$far['fee'], $far['min_order']]);
        $this->assertNull($quoter->quote($this->shop, 'M1 1AE'));

        $this->shop->update(['delivery_by' => 'postcode']);
        $this->assertSame(199, $quoter->quote($this->shop, 'N1 9GU')['fee']);
        $this->assertNull($quoter->quote($this->shop, 'NW1 8AB'));
    }

    public function test_postcode_areas_still_work_when_the_lookup_service_is_down(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        DeliveryArea::create(['shop_id' => $this->shop->id, 'type' => 'postcode', 'postcode' => 'N1', 'fee' => '3']);
        $this->shop->update(['delivery_by' => 'postcode']);
        $this->assertSame(300, app(DeliveryQuoter::class)->quote($this->shop, 'N1 9GU')['fee']);
        $this->shop->update(['delivery_by' => 'distance']);
        $this->expectException(PostcodeLookupFailed::class);
        app(DeliveryQuoter::class)->quote($this->shop, 'N1 9GU');
    }

    public function test_opening_hours_past_midnight_closed_days_and_pauses(): void
    {
        ShopHours::create(['shop_id' => $this->shop->id, 'service' => 'collection', 'weekday' => 5, 'opens' => '11:00', 'closes' => '01:00']);
        $this->shop->update(['online_enabled' => true]);
        $shop = $this->shop->fresh();
        $at = fn (string $time) => CarbonImmutable::parse($time, 'Europe/London'); // 3 July 2026 is a Friday, during BST
        $this->assertFalse($shop->isOpenFor('collection', $at('2026-07-03 10:59')));
        $this->assertTrue($shop->isOpenFor('collection', $at('2026-07-03 11:00')));
        $this->assertTrue($shop->isOpenFor('collection', $at('2026-07-04 00:59')));
        $this->assertFalse($shop->isOpenFor('collection', $at('2026-07-04 01:00')));
        $this->assertFalse($shop->isOpenFor('delivery', $at('2026-07-03 12:00')));
        $this->assertSame('2026-07-10 11:00', $shop->nextOpening('collection', $at('2026-07-04 02:00'))->format('Y-m-d H:i'));
        $shop->update(['closed_dates' => ['2026-07-03']]);
        $this->assertFalse($shop->isOpenFor('collection', $at('2026-07-03 12:00')));

        $this->travelTo($at('2026-07-10 12:00'));
        $this->assertTrue($shop->isTaking('collection'));
        $shop->update(['online_paused_until' => now()->addMinutes(30)]);
        $this->assertFalse($shop->isTaking('collection'));
        $this->travel(31)->minutes();
        $this->assertTrue($shop->isTaking('collection'));
    }

    public function test_shop_admin_sets_up_location_hours_and_areas(): void
    {
        $this->fakePostcodes();
        $this->context()->set($this->tenant, $this->shop);
        $page = Volt::actingAs($this->admin)->test('shop.online');
        $page->set('place.address', '45 High Street')->set('place.postcode', 'zz11zz')->call('findPostcode')->assertHasErrors('place.postcode');
        $page->set('place.postcode', 'n19gu')->call('findPostcode')->assertHasNoErrors()->assertSet('place.latitude', 51.5353)->call('savePlace')->assertHasNoErrors();
        $this->assertSame('N1 9GU', $this->shop->refresh()->postcode);

        $page->set('tab', 'hours')->set('hours.1.collection.open', true)->set('hours.1.collection.closes', '23:30')->call('copyHours')->call('saveHours')->assertHasNoErrors();
        $this->assertSame(['collection', 'delivery'], ShopHours::orderBy('service')->pluck('service')->all());
        $page->set('hours.1.collection.opens', 'late')->call('saveHours')->assertHasErrors('hours.1.collection.opens');

        $page->set('tab', 'delivery')->call('editArea')->set('area.max_miles', '2')->set('area.fee', '1.50')->call('saveArea')->assertHasNoErrors();
        $page->call('editArea')->set('area.max_miles', '2')->set('area.fee', '3')->call('saveArea')->assertHasErrors('area.max_miles');
        $page->set('settings.delivery_by', 'postcode')->call('editArea')->set('area.postcode', 'n1')->set('area.fee', '3')->call('saveArea')->assertHasNoErrors();
        $this->assertSame('N1', DeliveryArea::where('type', 'postcode')->sole()->postcode);
        $page->call('pause', 30);
        $this->assertTrue($this->shop->refresh()->isPaused());
    }

    public function test_a_cashier_cannot_open_the_setup_page(): void
    {
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->shop))->get("/burgerking/shops/{$this->shop->id}/online")->assertForbidden();
    }
}
