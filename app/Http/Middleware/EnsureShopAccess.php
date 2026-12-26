<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/** For /{tenant_slug}/shops/{shop}/... routes. Runs after EnsureTenantAccess. */
class EnsureShopAccess
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $shop = $request->route('shop');

        if (! $shop instanceof Shop) {
            $shop = Shop::find($shop);
        }

        abort_if($shop === null, 404);

        $user = Auth::guard('web')->user();
        abort_unless($user !== null && $shop->is_active && $user->canAccessShop($shop), 403);

        $this->context->setShop($shop);
        URL::defaults(['shop' => $shop->id]);

        return $next($request);
    }
}
