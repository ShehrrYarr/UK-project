<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Models\Storefront;
use App\Services\OnlineMenu;
use App\Services\ShopFinder;
use App\Support\Postcode;
use App\Support\StorePage;
use App\Support\StoreVisit;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The public storefront: no login, always one brand. */
class StoreController extends Controller
{
    public function __construct(private TenantContext $context, private StoreVisit $visit, private ShopFinder $finder, private OnlineMenu $menus) {}

    /** Route parameters by name, so the brand's slug does not land in the first argument. */
    public function callAction($method, $parameters)
    {
        unset($parameters['tenant_slug']);

        return $this->{$method}(...$parameters);
    }

    public function front(): View|RedirectResponse
    {
        if (! $this->isOpen()) {
            return redirect()->route('tenant.login');
        }

        return $this->show('front', $this->page());
    }

    public function menu(?int $shop = null): View|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);

        // A link to one shop's menu, for example from its social media page.
        if ($shop !== null) {
            $found = $this->finder->shops()->find($shop) ?? abort(404);
            $this->visit->choose($found, null);

            return redirect()->route('store.menu');
        }

        return $this->show('menu', $this->page());
    }

    public function preview(Request $request, string $page = 'front'): View
    {
        return $this->show($page, $this->page(preview: true, template: $request->query('template')));
    }

    public function legal(string $page): View
    {
        abort_unless($this->isOpen(), 404);

        return view('store.legal', ['s' => $this->page(), 'page' => $page]);
    }

    /** Shops around a postcode or a shared location. */
    public function near(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);

        return response()->json($this->finder->search($request->validate(ShopFinder::RULES)));
    }

    public function choose(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['shop_id' => 'required|integer', 'postcode' => 'nullable|string|max:12']);
        /** @var Shop $shop */
        $shop = $this->finder->shops()->find($data['shop_id']) ?? abort(404);
        $this->visit->choose($shop, Postcode::normalise($data['postcode'] ?? ''));

        return response()->json(['url' => route('store.menu')]);
    }

    private function show(string $view, StorePage $page): View
    {
        return view("store.templates.{$page->template}.{$view}", ['s' => $page]);
    }

    private function page(bool $preview = false, ?string $template = null): StorePage
    {
        return new StorePage($this->context->tenant(), Storefront::current(), $this->visit, $this->finder, $this->menus, $preview, $template);
    }

    private function isOpen(): bool
    {
        return Storefront::isOpen($this->context->tenant());
    }
}
