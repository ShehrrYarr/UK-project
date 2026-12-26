<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CrossTenantAccess;
use App\Tenancy\MissingTenantContext;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Livewire;
use Tests\BuildsTenants;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    private Shop $shopA;

    private Shop $shopB;

    private User $ownerA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->makeTenant('brand-a');
        $this->b = $this->makeTenant('brand-b');
        $this->context()->runAs($this->a, function () {
            $this->shopA = $this->makeShop();
            $this->ownerA = $this->makeUser(UserRole::SuperAdmin, attributes: ['email' => 'same@example.com']);
        });
        $this->context()->runAs($this->b, function () {
            $this->shopB = $this->makeShop();
            $this->makeUser(UserRole::SuperAdmin, attributes: ['email' => 'same@example.com', 'password' => 'other-password']);
        });

        Route::middleware(['web', 'tenant', 'tenant.access'])->prefix('{tenant_slug}')->group(function () {
            Route::get('_t/shops/{shop}', fn (Shop $shop) => $shop->name);
            Route::get('_t/owner', fn () => 'ok')->middleware('tenant.access:super_admin');
            Route::get('_t/shops/{shop}/pos', fn (Shop $shop) => 'pos '.app(TenantContext::class)->shopId())->middleware('shop.access');
        });
        Route::middleware(['web', 'god'])->get('god/_t', fn () => (string) Shop::count());
    }

    public function test_queries_only_see_the_current_tenant(): void
    {
        $this->context()->runAs($this->a, function () {
            $this->assertSame([$this->shopA->id], Shop::pluck('id')->all());
            $this->assertNull(Shop::find($this->shopB->id));
        });
        $this->assertSame(2, $this->context()->withoutTenant(fn () => Shop::count()));
    }

    public function test_queries_without_a_tenant_fail_instead_of_leaking(): void
    {
        $this->expectException(MissingTenantContext::class);
        Shop::count();
    }

    public function test_cannot_save_into_another_tenant(): void
    {
        $this->context()->set($this->a);
        $ingredient = new Ingredient(['name' => 'Beef', 'unit' => 'g']);
        $ingredient->tenant_id = $this->b->id;

        $this->expectException(CrossTenantAccess::class);
        $ingredient->save();
    }

    public function test_the_database_itself_rejects_cross_tenant_links(): void
    {
        $this->expectException(QueryException::class);
        DB::table('shop_user')->insert(['tenant_id' => $this->b->id, 'shop_id' => $this->shopB->id, 'user_id' => $this->ownerA->id]);
    }

    public function test_the_database_rejects_a_menu_item_in_another_shops_category(): void
    {
        $this->context()->set($this->a);
        $item = $this->makeMenuItem($this->shopA, 'Burger');
        $second = $this->makeShop('MAN');

        $this->expectException(QueryException::class);
        MenuItem::create(['shop_id' => $second->id, 'category_id' => $item->category_id, 'name' => 'X', 'price_eat_in' => 1, 'price_takeaway' => 1]);
    }

    public function test_route_binding_does_not_reveal_other_tenants_records(): void
    {
        $this->actingAs($this->ownerA, 'web');
        $this->get("/brand-a/_t/shops/{$this->shopA->id}")->assertOk()->assertSee('Shop CAM');
        $this->get("/brand-a/_t/shops/{$this->shopB->id}")->assertNotFound();
    }

    public function test_a_user_cannot_open_another_tenants_urls(): void
    {
        $this->actingAs($this->ownerA, 'web')->get("/brand-b/_t/shops/{$this->shopB->id}")->assertForbidden();
    }

    public function test_a_real_session_does_not_carry_over_to_another_tenant(): void
    {
        $key = Auth::guard('web')->getName();
        $this->withSession([$key => $this->ownerA->id])->get("/brand-b/_t/shops/{$this->shopB->id}")->assertRedirect('/brand-b/login');
    }

    public function test_guests_unknown_and_suspended_tenants(): void
    {
        $this->get('/brand-a/_t/owner')->assertRedirect('/brand-a/login');
        $this->get('/nobody/_t/owner')->assertNotFound();
        $this->a->update(['is_active' => false]);
        $this->get('/brand-a/_t/owner')->assertForbidden()->assertSee('currently unavailable');
    }

    public function test_same_email_logs_in_only_with_its_own_tenants_password(): void
    {
        $this->context()->set($this->a);
        $this->assertFalse(Auth::guard('web')->validate(['email' => 'same@example.com', 'password' => 'other-password']));
        $this->assertTrue(Auth::guard('web')->validate(['email' => 'same@example.com', 'password' => 'password']));
        $this->context()->set($this->b);
        $this->assertTrue(Auth::guard('web')->validate(['email' => 'same@example.com', 'password' => 'other-password']));
    }

    public function test_god_and_tenant_logins_are_separate(): void
    {
        $god = $this->context()->withoutTenant(fn () => $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']));

        $this->assertTrue(Auth::guard('god')->validate(['email' => 'god@example.com', 'password' => 'password']));
        $this->assertFalse(Auth::guard('god')->validate(['email' => 'same@example.com', 'password' => 'password']));
        $this->context()->set($this->a);
        $this->assertFalse(Auth::guard('web')->validate(['email' => 'god@example.com', 'password' => 'password']));
        $this->context()->clear();

        $this->get('/god/_t')->assertRedirect('/god/login');
        $this->actingAs($this->ownerA, 'web')->get('/god/_t')->assertRedirect('/god/login');
        $this->actingAs($god, 'god')->get('/god/_t')->assertOk()->assertSee('2');
    }

    public function test_god_emails_are_unique(): void
    {
        $this->expectException(QueryException::class);
        $this->context()->withoutTenant(function () {
            $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']);
            $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']);
        });
    }

    public function test_staff_reach_only_their_assigned_shops_and_roles(): void
    {
        [$cashier, $second, $third] = $this->context()->runAs($this->a, function () {
            $second = $this->makeShop('MAN');
            $cashier = $this->makeUser(UserRole::Cashier, $this->shopA);
            $cashier->assignToShop($second);

            return [$cashier, $second, $this->makeShop('LDS')];
        });

        $this->actingAs($cashier, 'web');
        $this->get("/brand-a/_t/shops/{$this->shopA->id}/pos")->assertOk()->assertSee("pos {$this->shopA->id}");
        $this->get("/brand-a/_t/shops/{$second->id}/pos")->assertOk();
        $this->get("/brand-a/_t/shops/{$third->id}/pos")->assertForbidden();
        $this->get('/brand-a/_t/owner')->assertForbidden();

        $cashier->update(['is_active' => false]);
        $this->get("/brand-a/_t/shops/{$this->shopA->id}/pos")->assertForbidden();
    }

    public function test_livewire_updates_stay_inside_the_tenant(): void
    {
        Livewire::component('shop-counter', ShopCounter::class);
        Route::middleware(['web', 'tenant', 'tenant.access'])->get('{tenant_slug}/_t/livewire', fn () => Blade::render('<livewire:shop-counter />'));
        $this->actingAs($this->ownerA, 'web');

        $html = $this->get('/brand-a/_t/livewire')->assertOk()->assertSee('count 1')->getContent();
        preg_match('/wire:snapshot="([^"]+)"/', $html, $match);
        $payload = ['components' => [[
            'snapshot' => html_entity_decode($match[1]), 'updates' => [], 'calls' => [['path' => '', 'method' => 'recount', 'params' => []]],
        ]]];

        // A fresh request: nothing may survive from the page load.
        $this->context()->clear();
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), $payload)->assertOk()->assertSee('count 1');

        // The same snapshot is refused once the user loses access.
        $this->ownerA->update(['is_active' => false]);
        $this->context()->clear();
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), $payload)->assertForbidden();
    }

    public function test_reserved_and_malformed_slugs_are_rejected(): void
    {
        foreach (['god', 'livewire', 'Has Space', 'UPPER', '-x', ''] as $slug) {
            $this->assertFalse(Tenant::isValidSlug($slug), $slug);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->makeTenant('god');
    }
}

class ShopCounter extends Component
{
    public int $count = 0;

    public function mount(): void
    {
        $this->recount();
    }

    public function recount(): void
    {
        $this->count = Shop::count();
    }

    public function render(): string
    {
        return '<div>count {{ $count }}</div>';
    }
}
