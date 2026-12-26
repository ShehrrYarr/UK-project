<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Storefront;
use App\Services\OnlineMenu;
use App\Services\ShopFinder;
use App\Support\StorePage;
use App\Support\StoreVisit;
use App\Tenancy\TenantContext;
use Illuminate\Http\Response;

/** What the storefront's personal pages share. */
trait ServesStorefront
{
    /** Route parameters by name, so the brand's slug does not land in the first argument. */
    public function callAction($method, $parameters)
    {
        unset($parameters['tenant_slug']);

        return $this->{$method}(...$parameters);
    }

    protected function storePage(): StorePage
    {
        return new StorePage(app(TenantContext::class)->tenant(), Storefront::current(), app(StoreVisit::class), app(ShopFinder::class), app(OnlineMenu::class));
    }

    /** Part of the plan, switched on by the brand and published at least once. */
    protected function isOpen(): bool
    {
        return app(TenantContext::class)->tenant()->hasOnlineOrdering() && Storefront::where('is_live', true)->whereNotNull('published_at')->exists();
    }

    /** These pages hold personal details, and the address of some is the only key to them. */
    protected function private(Response $response): Response
    {
        return $response->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'same-origin', 'X-Robots-Tag' => 'noindex']);
    }
}
