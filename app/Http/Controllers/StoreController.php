<?php

namespace App\Http\Controllers;

use App\Exceptions\PostcodeLookupFailed;
use App\Models\Shop;
use App\Models\Storefront;
use App\Services\DeliveryQuoter;
use App\Services\OnlineMenu;
use App\Services\PostcodeLookup;
use App\Services\ShopFinder;
use App\Support\StorePage;
use App\Support\StoreVisit;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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
            $this->visit->choose($found, $found->collection_enabled ? 'collection' : 'delivery', null, null);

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
    public function near(Request $request, PostcodeLookup $postcodes): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['postcode' => 'nullable|string|max:12', 'lat' => 'required_without:postcode|numeric|between:-90,90', 'lng' => 'required_without:postcode|numeric|between:-180,180']);

        try {
            if ($data['postcode'] ?? null) {
                $place = $postcodes->find($data['postcode']) ?? throw ValidationException::withMessages(['postcode' => 'We could not find that postcode. Check it and try again.']);
                $postcode = $place['postcode'];
            } else {
                $place = ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng']];
                $postcode = $postcodes->nearest($place['lat'], $place['lng']);
            }
        } catch (PostcodeLookupFailed) {
            if ($data['postcode'] ?? null) {
                throw ValidationException::withMessages(['postcode' => 'We cannot look up postcodes right now. Please pick your shop from the list.']);
            }
            $postcode = null;
        }

        return response()->json(['postcode' => $postcode, 'from' => ['lat' => $place['lat'], 'lng' => $place['lng']], 'shops' => $this->finder->near($place, $postcode)]);
    }

    public function choose(Request $request, DeliveryQuoter $quoter): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['shop_id' => 'required|integer', 'service' => 'required|in:collection,delivery', 'postcode' => 'nullable|required_if:service,delivery|string|max:12'],
            ['postcode.required_if' => 'Enter your postcode so we can check that we deliver to you.']);
        /** @var Shop $shop */
        $shop = $this->finder->shops()->find($data['shop_id']) ?? abort(404);
        if (! $shop->offers($data['service'])) {
            throw ValidationException::withMessages(['service' => "{$shop->name} does not offer {$data['service']}."]);
        }

        $quote = null;
        if ($data['service'] === 'delivery') {
            try {
                $quote = $quoter->quote($shop, $data['postcode']);
            } catch (PostcodeLookupFailed) {
                throw ValidationException::withMessages(['postcode' => 'We cannot check delivery addresses right now. Try again shortly, or choose collection.']);
            }
            if ($quote === null) {
                throw ValidationException::withMessages(['postcode' => "{$shop->name} does not deliver to {$data['postcode']}."]);
            }
        }
        $this->visit->choose($shop, $data['service'], $quote['postcode'] ?? $data['postcode'] ?? null, $quote ? ['fee' => $quote['fee'], 'min_order' => $quote['min_order']] : null);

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

    /** Part of the plan, switched on by the brand and published at least once. */
    private function isOpen(): bool
    {
        return $this->context->tenant()->hasOnlineOrdering()
            && Storefront::where('is_live', true)->whereNotNull('published_at')->exists();
    }
}
