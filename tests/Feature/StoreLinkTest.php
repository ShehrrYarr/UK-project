<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Support\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\BuildsTenants;
use Tests\TestCase;

/** /{brand}/app.json, which tells an app which brand and which API belong to a store link. */
class StoreLinkTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        $this->tenant = $this->makeTenant('grill-house');
    }

    public function test_the_platform_address_names_the_brand_and_the_api_and_nothing_else(): void
    {
        $this->tenant->update(['logo_path' => 'logos/grill.png']);
        $response = $this->get('https://localhost/grill-house/app.json')->assertOk()->assertExactJson([
            'brand' => ['name' => 'Grill House', 'slug' => 'grill-house', 'logo' => 'https://localhost/storage/logos/grill.png'],
            'api' => 'https://localhost/api/v1',
        ]);
        $this->assertSame([], $response->headers->getCookies());

        $this->tenant->update(['logo_path' => null]);
        $this->get('/grill-house/app.json')->assertOk()->assertJsonPath('brand.logo', null);
    }

    public function test_an_install_in_a_subfolder_names_the_subfolder(): void
    {
        $server = ['SCRIPT_NAME' => '/ufms/index.php', 'SCRIPT_FILENAME' => public_path('index.php'), 'PHP_SELF' => '/ufms/index.php'];
        $this->withServerVariables($server)->get('https://localhost/ufms/grill-house/app.json')->assertOk()->assertJsonPath('api', 'https://localhost/ufms/api/v1');
    }

    public function test_the_brands_own_domain_names_itself(): void
    {
        $this->tenant->update(['domain' => 'grill.example', 'domain_live' => true, 'logo_path' => 'logos/grill.png']);
        $this->get('https://grill.example/app.json')->assertOk()->assertJsonPath('api', 'https://grill.example/api/v1')
            ->assertJsonPath('brand', ['name' => 'Grill House', 'slug' => 'grill-house', 'logo' => 'https://grill.example/storage/logos/grill.png']);
        $this->get('https://www.grill.example/app.json')->assertRedirect('https://grill.example/app.json');
    }

    public function test_the_platform_still_answers_when_the_brand_has_its_own_domain(): void
    {
        $this->tenant->update(['domain' => 'grill.example', 'domain_live' => true]);
        $this->get('https://localhost/grill-house/app.json')->assertOk()->assertJsonPath('api', 'https://localhost/api/v1');
    }

    public function test_unknown_and_suspended_brands(): void
    {
        $this->get('/nobody/app.json')->assertNotFound()->assertJsonPath('reason', 'unknown_brand');
        $this->get('/grill-house/login/app.json')->assertNotFound();
        $this->get('/app.json')->assertNotFound();
        $this->tenant->update(['is_active' => false]);
        $this->get('/grill-house/app.json')->assertForbidden()->assertExactJson(['message' => 'This brand has been suspended.', 'reason' => 'suspended']);
    }

    public function test_it_has_a_request_limit(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/grill-house/app.json')->assertOk();
        }
        $this->get('/grill-house/app.json')->assertTooManyRequests();
    }

    public function test_the_shops_settings_show_the_link_and_its_code(): void
    {
        $this->context()->set($this->tenant);
        $shop = $this->makeShop();
        $this->context()->setShop($shop);
        $this->actingAs($this->makeUser(UserRole::ShopAdmin, $shop));
        URL::defaults(['tenant_slug' => 'grill-house', 'shop' => $shop->id]);

        $this->get("/grill-house/shops/{$shop->id}/settings")->assertOk()->assertSee('value="http://localhost/grill-house"', false)
            ->assertSee(QrCode::svg('http://localhost/grill-house', 'QR code with the store link'), false);

        $this->tenant->update(['domain' => 'grill.example', 'domain_live' => true]);
        $this->get("https://grill.example/shops/{$shop->id}/settings")->assertOk()->assertSee('value="https://grill.example"', false);
    }
}
