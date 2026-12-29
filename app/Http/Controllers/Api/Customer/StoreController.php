<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\Storefront;
use App\Services\OnlineMenu;
use App\Services\ShopFinder;
use App\Services\StoreCheckout;
use App\Support\StoreContent;
use App\Support\StoreTemplates;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the customer app shows before anyone orders: the brand, its shops and a shop's menu. */
class StoreController extends Controller
{
    use FindsShop;

    public function __construct(private TenantContext $context, private ShopFinder $finder, private StoreCheckout $checkout) {}

    public function home(): JsonResponse
    {
        $tenant = $this->context->tenant();
        $store = new StoreContent(Storefront::current());
        $brand = $store->colour('brand');
        $accent = $store->colour('accent');

        return response()->json([
            'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug, 'logo' => $tenant->logoUrl(), 'is_demo' => $tenant->is_demo],
            'colours' => ['brand' => $brand, 'on_brand' => StoreTemplates::textOn($brand), 'accent' => $accent, 'on_accent' => StoreTemplates::textOn($accent)],
            'timezone' => tenant_timezone(),
            'headline' => $store->text('headline'), 'subheadline' => $store->text('subheadline'), 'announcement' => $store->text('announcement'),
            'banners' => $store->banners(), 'offers' => $store->offers(),
            'about' => $store->shows('about') && $store->text('about_text') !== '' ? ['title' => $store->text('about_title'), 'text' => $store->text('about_text')] : null,
            'social' => (object) $store->social(),
            'points' => $this->checkout->points($this->customer()),
            'links' => ['website' => $tenant->address(), 'privacy' => $tenant->address('info/privacy'), 'terms' => $tenant->address('info/terms')],
            'shops' => $this->finder->near(null),
        ]);
    }

    /** Nearest first. A POST, so nobody's location ends up in a log of addresses. */
    public function near(Request $request): JsonResponse
    {
        return response()->json($this->finder->search($request->validate(ShopFinder::RULES)));
    }

    public function menu(Request $request, OnlineMenu $menus, int $shop): JsonResponse
    {
        $found = $this->shop($shop);
        $menu = $menus->forApp($found);
        $hash = hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR));

        return response()->json([
            'shop' => $this->finder->describe($found),
            'checkout' => $this->checkout->payments($found) + ['promo_codes' => PromoCode::where('is_active', true)->exists()],
            'menu_hash' => $hash,
            'menu' => $request->query('hash') === $hash ? null : $menu,
        ]);
    }
}
