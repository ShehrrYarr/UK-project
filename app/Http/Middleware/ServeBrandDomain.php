<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a brand's own domain serve the same routes as /{slug} on the platform:
 * burgerking.com/menu is handled as /burgerking/menu, and every link built during
 * that request leaves the slug out again.
 */
class ServeBrandDomain
{
    /** Shared by all brands, so never prefixed. */
    private const SHARED = '#^/(api|livewire|storage|tv|up)(/|$)#';

    public function handle(Request $request, Closure $next): Response
    {
        $host = Str::lower($request->getHost());
        $bare = Str::after($host, 'www.');

        if ($host === parse_url((string) config('app.url'), PHP_URL_HOST) || filter_var($host, FILTER_VALIDATE_IP)) {
            return $next($request);
        }

        $tenant = Tenant::whereIn('domain', [$host, $bare])->first();
        if ($tenant === null) {
            return $next($request);
        }

        $path = $request->getPathInfo();
        $query = $request->getQueryString() ? '?'.$request->getQueryString() : '';
        $origin = $request->getScheme().'://'.$tenant->domain.($request->getPort() && ! in_array($request->getPort(), [80, 443], true) ? ':'.$request->getPort() : '');

        // One address per page: no "www." twin, and no slug left in the path.
        $withoutSlug = preg_replace('#^/'.preg_quote($tenant->slug, '#').'(?=/|$)#', '', $path);
        if ($request->isMethodSafe() && ($host !== $tenant->domain || $withoutSlug !== $path)) {
            return redirect()->away($origin.($withoutSlug === '' ? '/' : $withoutSlug).$query);
        }

        URL::formatPathUsing(fn (string $target) => preg_replace('#^/?'.preg_quote($tenant->slug, '#').'(?=[/?]|$)#', '', $target) ?: '/');

        if (preg_match(self::SHARED, $path)) {
            return $next($request);
        }

        return $next($request->duplicate(server: ['REQUEST_URI' => $request->getBaseUrl().'/'.$tenant->slug.($path === '/' ? '' : $path).$query] + $request->server->all()));
    }
}
