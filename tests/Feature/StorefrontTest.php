<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DeliveryArea;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Plan;
use App\Models\ServiceFee;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\Storefront;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Services\MenuCopier;
use App\Services\OnlineMenu;
use App\Support\StoreTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private Shop $far;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $this->tenant = $this->makeTenant('grill-house');
        $this->context()->set($this->tenant);
        TaxRate::create(['name' => 'Standard', 'rate' => '20', 'is_default' => true]);
        $online = ['online_enabled' => true, 'collection_enabled' => true, 'delivery_enabled' => true];
        $this->shop = $this->makeShop('CAM', $online + ['latitude' => 51.5413, 'longitude' => -0.1434]);
        $this->far = $this->makeShop('MAN', $online + ['latitude' => 53.4808, 'longitude' => -2.2374]);
        foreach ([$this->shop, $this->far] as $shop) {
            DeliveryArea::create(['shop_id' => $shop->id, 'type' => 'distance', 'max_miles' => '3', 'fee' => '2.50', 'min_order' => '12.00']);
            foreach (range(1, 7) as $day) {
                ShopHours::create(['shop_id' => $shop->id, 'service' => 'collection', 'weekday' => $day, 'opens' => '00:00', 'closes' => '23:59']);
            }
            $this->makeMenuItem($shop, "Burger {$shop->code}");
        }
        $this->openStorefront();
        URL::defaults(['tenant_slug' => 'grill-house']);
        Http::preventStrayRequests();
        Http::fake([
            '*/postcodes/NW1%208AB' => Http::response(['result' => ['latitude' => 51.5413, 'longitude' => -0.1434]]),
            '*/postcodes?*' => Http::response(['result' => [['postcode' => 'NW1 8AB']]]),
            '*' => Http::response(['error' => 'Postcode not found'], 404),
        ]);
    }

    private function openStorefront(string $template = 'bold'): Storefront
    {
        $storefront = Storefront::current();
        $storefront->update(['template' => $template, 'is_live' => true]);
        $storefront->publish();

        return $storefront;
    }

    public function test_every_template_shows_its_front_page_and_menu(): void
    {
        $this->assertCount(7, StoreTemplates::ALL);
        foreach (StoreTemplates::ALL as $key => $template) {
            $this->openStorefront($key);
            $this->get('/grill-house')->assertOk()->assertSee($template['headline'])->assertSee("store/{$key}.css")->assertSee('Shop CAM');
            $this->get('/grill-house/menu')->assertOk()->assertSee('Burger CAM')->assertSee('£5.50');
            foreach (["css/store/{$key}.css", "images/store/{$template['hero']}.jpg", "images/store/{$template['second']}.jpg", "images/store/templates/{$key}.jpg"] as $file) {
                $this->assertFileExists(public_path("assets/{$file}"));
            }
        }
        $this->get('/grill-house/info/privacy')->assertOk()->assertSee('Your rights');
        $this->get('/grill-house/info/terms')->assertOk();
    }

    public function test_storefront_needs_the_plan_and_to_be_switched_on(): void
    {
        Storefront::current()->update(['is_live' => false]);
        $this->get('/grill-house')->assertRedirect('/grill-house/login');
        $this->get('/grill-house/menu')->assertNotFound();
        $this->postJson('/grill-house/shops-near', ['postcode' => 'NW1 8AB'])->assertNotFound();

        Storefront::current()->update(['is_live' => true]);
        $this->tenant->update(['plan_id' => Plan::create(['name' => 'Basic', 'online_ordering' => false])->id]);
        $this->get('/grill-house')->assertRedirect('/grill-house/login');
        $owner = $this->makeUser(UserRole::SuperAdmin);
        $this->actingAs($owner)->get('/grill-house/settings')->assertNotFound();
    }

    public function test_shops_are_listed_nearest_first_by_postcode_or_location(): void
    {
        $this->postJson('/grill-house/shops-near', ['postcode' => 'nw18ab'])->assertOk()
            ->assertJsonPath('postcode', 'NW1 8AB')->assertJsonPath('shops.0.id', $this->shop->id)
            ->assertJsonPath('shops.0.delivery.quote', ['fee' => 250, 'min_order' => 1200])->assertJsonPath('shops.1.delivery.reaches', false);
        $this->postJson('/grill-house/shops-near', ['lat' => 53.48, 'lng' => -2.24])->assertOk()->assertJsonPath('shops.0.id', $this->far->id)->assertJsonPath('postcode', 'NW1 8AB');
        $this->postJson('/grill-house/shops-near', ['postcode' => 'ZZ99 9ZZ'])->assertJsonValidationErrorFor('postcode');
        $this->postJson('/grill-house/shops-near', [])->assertUnprocessable();
    }

    public function test_choosing_a_shop_checks_the_delivery_area_and_the_brand(): void
    {
        $choose = fn (array $data) => $this->postJson('/grill-house/choose-shop-online', $data);
        $choose(['shop_id' => $this->shop->id, 'service' => 'delivery'])->assertJsonValidationErrorFor('postcode');
        $choose(['shop_id' => $this->far->id, 'service' => 'delivery', 'postcode' => 'NW1 8AB'])->assertJsonValidationErrorFor('postcode');
        $choose(['shop_id' => $this->shop->id, 'service' => 'delivery', 'postcode' => 'nw1 8ab'])->assertOk();
        $this->get('/grill-house/menu')->assertSee('Delivery to NW1 8AB')->assertSee('Burger CAM')->assertDontSee('Burger MAN');

        $this->context()->clear();
        $other = $this->context()->runAs($this->makeTenant('other-brand'), fn () => $this->makeShop('OTH', ['online_enabled' => true, 'collection_enabled' => true]));
        $choose(['shop_id' => $other->id, 'service' => 'collection'])->assertNotFound();
        $this->get("/grill-house/menu/{$other->id}")->assertNotFound();
        $this->get("/grill-house/menu/{$this->far->id}")->assertRedirect('/grill-house/menu');
        $this->get('/grill-house/menu')->assertSee('Burger MAN');
    }

    public function test_online_menu_uses_online_prices_and_hides_items(): void
    {
        $burger = MenuItem::where('name', 'Burger CAM')->sole();
        $burger->update(['price_online' => '6.10', 'is_featured' => true]);
        $this->makeMenuItem($this->shop, 'Staff meal', [], ['is_online' => false]);
        ServiceFee::create(['shop_id' => $this->shop->id, 'name' => 'Bag', 'type' => 'fixed', 'value' => '0.10', 'applies_to' => 'takeaway', 'is_automatic' => true, 'is_active' => true]);
        ServiceFee::create(['shop_id' => $this->shop->id, 'name' => 'Table service', 'type' => 'percent', 'value' => '10', 'applies_to' => 'eat_in', 'is_automatic' => true, 'is_active' => true]);

        $menu = app(OnlineMenu::class)->forBrowser($this->shop);
        $this->assertSame([['Burger CAM', 610, true]], array_map(fn ($item) => [$item['name'], $item['takeaway'], $item['featured']], $menu['items']));
        $this->assertSame(['Bag'], array_column($menu['fees'], 'name'));

        // The till adds VAT on top, but shoppers must see the full price.
        $this->shop->update(['prices_include_vat' => false]);
        $menu = app(OnlineMenu::class)->forBrowser($this->shop->fresh());
        $this->assertTrue($menu['prices_include_vat']);
        $this->assertSame([732, 12], [$menu['items'][0]['takeaway'], $menu['fees'][0]['value']]);
    }

    public function test_items_sell_out_only_where_the_shop_blocks_sales(): void
    {
        $bun = Ingredient::create(['name' => 'Bun', 'unit' => 'pcs']);
        $this->makeMenuItem($this->shop, 'Bun', [$bun->id => '1']);
        $soldOut = fn () => collect(app(OnlineMenu::class)->forBrowser($this->shop->fresh())['items'])->pluck('sold_out', 'name')->all();
        $this->assertFalse($soldOut()['Bun']);
        $this->shop->update(['block_out_of_stock' => true]);
        $this->assertSame(['Bun' => true, 'Burger CAM' => false], collect($soldOut())->sortKeys()->all());
    }

    public function test_owner_edits_a_draft_and_publishes_it(): void
    {
        $owner = $this->makeUser(UserRole::SuperAdmin);
        $this->actingAs($owner)->get('/grill-house/settings')->assertOk()->assertSee('Premium Kitchen');
        $page = Volt::test('tenant.settings')->call('choose', 'premium')->set('content.headline', 'Hello <b>you</b>')->set('content.brand_color', '#123456')
            ->call('addOffer')->set('content.offers.0.title', 'Two for one')->call('save')->assertHasNoErrors();

        $this->get('/grill-house')->assertSee(StoreTemplates::get('bold')['headline'])->assertDontSee('Two for one');
        $this->get('/grill-house/store-preview')->assertOk()->assertSee('Two for one')->assertSee('Hello &lt;b&gt;you', false)->assertSee('store/premium.css');
        $this->get('/grill-house/store-preview/menu?template=retro')->assertOk()->assertSee('store/retro.css');

        $page->call('publish')->assertHasNoErrors();
        $this->get('/grill-house')->assertSee('Two for one')->assertSee('--brand:#123456;--on-brand:#ffffff', false);

        $page->set('content.instagram', 'javascript:alert(1)')->call('publish')->assertHasErrors('content.instagram');
        $page->set('content.instagram', '')->set('content.brand_color', 'red;}')->call('publish')->assertHasErrors('content.brand_color');
    }

    public function test_pictures_are_stored_and_paths_cannot_be_forged(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        $page = Volt::test('tenant.settings')->set('heroImage', UploadedFile::fake()->image('hero.jpg', 1600, 900))->assertHasNoErrors();
        $path = Storefront::current()->content['hero_image'];
        Storage::disk('public')->assertExists($path);
        $page->set('content.hero_image', '../../.env')->call('save');
        $this->assertSame($path, Storefront::current()->content['hero_image']);
        $page->call('removeImage', 'hero');
        $this->assertNull(Storefront::current()->content['hero_image']);
        $page->set('heroImage', UploadedFile::fake()->create('x.svg', 5, 'image/svg+xml'))->assertHasErrors('heroImage');
        $page->set('logo', UploadedFile::fake()->image('logo.png'))->assertHasNoErrors();
        Storage::disk('public')->assertExists($this->tenant->fresh()->logo_path);
    }

    public function test_only_the_owner_sees_settings_and_the_preview(): void
    {
        $this->get('/grill-house/store-preview')->assertRedirect('/grill-house/login');
        $this->actingAs($this->makeUser(UserRole::ShopAdmin, $this->shop));
        $this->get('/grill-house/settings')->assertForbidden();
        $this->get('/grill-house/store-preview')->assertForbidden();
    }

    public function test_online_settings_are_copied_with_the_menu(): void
    {
        MenuItem::where('name', 'Burger CAM')->update(['price_online' => '9.99', 'is_online' => false, 'is_featured' => true]);
        $new = $this->makeShop('NEW');
        app(MenuCopier::class)->copy($this->shop, $new);
        $copy = MenuItem::where('shop_id', $new->id)->sole();
        $this->assertSame(['9.99', false, true], [$copy->price_online, $copy->is_online, $copy->is_featured]);
    }

    public function test_text_colour_stays_readable(): void
    {
        $this->assertSame(['#111111', '#ffffff', '#ffffff'], array_map(StoreTemplates::textOn(...), ['#ffd400', '#123456', '#6b1d34']));
    }
}
