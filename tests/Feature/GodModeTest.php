<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Shop;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioner;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsTenants;
use Tests\TestCase;

class GodModeTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private User $god;

    protected function setUp(): void
    {
        parent::setUp();
        $this->god = $this->context()->withoutTenant(fn () => $this->makeUser(UserRole::God, attributes: ['email' => 'god@example.com']));
    }

    private function brand(string $slug = 'grill-house'): Tenant
    {
        return app(TenantProvisioner::class)->create(
            ['name' => 'Grill House', 'slug' => $slug, 'is_active' => true],
            ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password'],
        );
    }

    public function test_login_page_and_pages_render(): void
    {
        $this->get('/god/login')->assertOk()->assertSee('GOD Mode');
        $this->get('/god/tenants')->assertRedirect('/god/login');
        $this->brand();
        $this->actingAs($this->god, 'god');
        foreach (['dashboard', 'tenants', 'plans'] as $page) {
            $this->get("/god/{$page}")->assertOk();
        }
    }

    public function test_login_rejects_bad_details_and_locks_after_five_tries(): void
    {
        $page = Volt::test('god.login')->set('email', 'god@example.com')->set('password', 'nope');
        for ($i = 0; $i < 5; $i++) {
            $page->call('login')->assertHasErrors('email');
        }
        $page->set('password', 'password')->call('login')->assertHasErrors('email');
        $this->assertFalse(Auth::guard('god')->check());
        $this->travel(2)->minutes();
        $page->call('login')->assertHasNoErrors()->assertRedirect(route('god.dashboard'));
        $this->assertTrue(Auth::guard('god')->check());
    }

    public function test_creates_a_tenant_with_owner_logo_and_vat_rates(): void
    {
        Storage::fake('public');
        $this->context()->bypass();
        $page = Volt::actingAs($this->god, 'god')->test('god.tenants')->call('create')
            ->set('form.name', 'Burger Kingdom')->assertSet('form.slug', 'burger-kingdom')
            ->set('form.vat_number', 'GB 123 4567 89')
            ->set('logo', UploadedFile::fake()->image('logo.png'))
            ->set('owner', ['name' => 'Olive', 'email' => 'olive@example.com', 'password' => 'long-enough'])
            ->call('save')->assertHasNoErrors();

        $tenant = Tenant::where('slug', 'burger-kingdom')->firstOrFail();
        Storage::disk('public')->assertExists($tenant->logo_path);
        $this->context()->runAs($tenant, function () {
            $this->assertSame(['0.00', '5.00', '20.00'], TaxRate::orderBy('rate')->pluck('rate')->all());
            $this->assertSame(UserRole::SuperAdmin, User::sole()->role);
        });

        $page->call('create')->set('form.slug', 'burger-kingdom')->call('save')->assertHasErrors('form.slug');
        $page->set('form.slug', 'god')->call('save')->assertHasErrors('form.slug');
    }

    public function test_suspend_archive_and_restore(): void
    {
        $tenant = $this->brand();
        $this->context()->bypass();
        $page = Volt::actingAs($this->god, 'god')->test('god.tenants');

        $page->call('toggle', $tenant->id);
        $this->get('/grill-house/login')->assertForbidden()->assertSee('currently unavailable');
        $this->context()->bypass();
        $page->call('toggle', $tenant->id)->call('archive', $tenant->id);
        $this->get('/grill-house/login')->assertNotFound();
        $this->context()->bypass();
        $page->call('restore', $tenant->id);
        $this->get('/grill-house/login')->assertOk()->assertSee('Grill House');
    }

    public function test_impersonation_keeps_the_god_login(): void
    {
        $tenant = $this->brand();
        $this->actingAs($this->god, 'god');

        $this->post("/god/tenants/{$tenant->id}/impersonate")->assertRedirect('/grill-house/dashboard');
        $this->assertSame('owner@example.com', Auth::guard('web')->user()->email);
        $this->assertSame($tenant->id, session('impersonating'));

        $this->post('/god/impersonation/exit')->assertRedirect('/god/tenants');
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertTrue(Auth::guard('god')->check());
        $this->assertNull(session('impersonating'));
    }

    public function test_only_god_can_impersonate(): void
    {
        $tenant = $this->brand();
        $owner = $this->context()->runAs($tenant, fn () => User::sole());
        $this->actingAs($owner, 'web')->post("/god/tenants/{$tenant->id}/impersonate")->assertRedirect('/god/login');
    }

    public function test_tenant_login_uses_the_brand_and_ignores_foreign_return_urls(): void
    {
        $tenant = $this->brand();
        $this->get('/grill-house/login')->assertOk()->assertSee('Grill House')->assertDontSee('GOD Mode');
        $this->context()->set($tenant);
        URL::defaults(['tenant_slug' => $tenant->slug]);
        session(['url.intended' => url('/other-brand/dashboard')]);

        Volt::test('tenant.login')->set('email', 'owner@example.com')->set('password', 'secret-password')
            ->call('login')->assertRedirect(url('/grill-house/home'));
        $this->assertSame(0, Shop::count());
    }

    public function test_owner_command_creates_a_login_and_resets_its_password(): void
    {
        $this->artisan('usfms:owner')->expectsQuestion('Email address', 'boss@example.com')->expectsQuestion('Name', 'Pat Boss')
            ->expectsQuestion('Password', 'first-long-password')->expectsQuestion('The same password again', 'a typo')->assertFailed();
        $find = fn () => $this->context()->withoutTenant(fn () => User::where('email', 'boss@example.com')->first());
        $this->assertNull($find());

        $this->artisan('usfms:owner')->expectsQuestion('Email address', 'boss@example.com')->expectsQuestion('Name', 'Pat Boss')
            ->expectsQuestion('Password', 'first-long-password')->expectsQuestion('The same password again', 'first-long-password')->assertSuccessful();
        $this->artisan('usfms:owner')->expectsQuestion('Email address', 'boss@example.com')
            ->expectsQuestion('New password for Pat Boss', 'second-long-password')->expectsQuestion('The same password again', 'second-long-password')->assertSuccessful();
        $this->assertSame([UserRole::God, null, true], [$find()->role, $find()->tenant_id, $find()->is_active]);
        $this->assertTrue(password_verify('second-long-password', $find()->password));
    }

    public function test_demo_logins_cannot_reach_a_live_server(): void
    {
        $this->app['env'] = 'production';
        $this->expectExceptionMessage('public passwords');
        app(DatabaseSeeder::class)->run($this->context());
    }
}
