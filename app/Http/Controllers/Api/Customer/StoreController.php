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
        $menu = $this->menuForApp($menus->forBrowser($found));
        $hash = hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR));

        return response()->json([
            'shop' => $this->finder->describe($found),
            'checkout' => $this->checkout->payments($found) + ['promo_codes' => PromoCode::where('is_active', true)->exists()],
            'menu_hash' => $hash,
            'menu' => $request->query('hash') === $hash ? null : $menu,
        ]);
    }

    /**
     * Only what the app shows. Prices are calculated by the server, so VAT rates and fees stay out.
     *
     * @param  array<string, mixed>  $menu  from OnlineMenu::forBrowser()
     * @return array<string, mixed>
     */
    private function menuForApp(array $menu): array
    {
        $shown = collect($menu['items'])->where('hidden', false)->values();
        $lists = OnlineMenu::highlights($shown);

        return [
            'highlights' => $lists->map(fn (array $list) => ['id' => $list['id'], 'name' => $list['name'], 'items' => $list['items']->pluck('id')])->all(),
            'suggestions' => $lists->flatMap(fn (array $list) => $list['items'])->where('sold_out', false)->pluck('id')->unique()->values()->all(),
            'categories' => array_map(fn (array $category) => $category + ['items' => $shown->where('category_id', $category['id'])->pluck('id')->values()], $menu['categories']),
            'items' => array_map(fn (array $item) => [
                'id' => $item['id'], 'type' => $item['type'], 'name' => $item['name'], 'description' => $item['description'], 'image' => $item['image'],
                'price' => $item['takeaway'], 'sold_out' => $item['sold_out'], 'only_in_meals' => $item['hidden'],
                // What a meal contains depends on the dishes chosen in it. An empty list would read as "none".
                'allergens' => $item['type'] === 'combo' ? null : $item['allergens'],
                'groups' => $item['groups'], 'slots' => $item['slots'],
            ], $menu['items']),
            'groups' => $menu['groups'],
        ];
    }
}
