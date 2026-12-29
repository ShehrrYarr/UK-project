<?php

namespace App\Http\Middleware;

use App\Exceptions\PosException;
use App\Models\CustomerToken;
use App\Models\Storefront;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * For /api/v1/store/{brand}, the customer app. The address names the brand, and everything after this is limited to it.
 * Guests need no token. "store:customer" is for requests that only make sense with an account.
 */
class OpenStoreForApp
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, ?string $who = null): Response
    {
        $tenant = Tenant::where('slug', (string) $request->route('brand'))->first() ?? throw new PosException('There is no store at this address.', 'unknown_brand', 404);
        if (! $tenant->is_active) {
            throw new PosException('This brand has been suspended.', 'suspended', 403);
        }
        $this->context->set($tenant);
        URL::defaults(['tenant_slug' => $tenant->slug]);
        $request->route()->forgetParameter('brand');
        if (! Storefront::isOpen($tenant)) {
            throw new PosException("{$tenant->name} is not taking online orders at the moment.", 'store_closed', 404);
        }

        $token = $request->bearerToken();
        $login = $token ? CustomerToken::findByToken($token) : null;
        // Also when signing in is optional: otherwise someone who thinks they are signed in would order without their points.
        if (($token || $who === 'customer') && $login === null) {
            throw new PosException('You are not signed in any more. Sign in again.', 'signed_out', 401);
        }
        $login?->used();
        $request->attributes->set('login', $login);
        $request->attributes->set('customer', $login?->customer);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
