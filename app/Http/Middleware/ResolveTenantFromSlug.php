<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantFromSlug
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Tenant::where('slug', (string) $request->route('tenant_slug'))->first();

        abort_if($tenant === null, 404);

        if (! $tenant->is_active) {
            return response()->view('errors.tenant-suspended', ['tenant' => $tenant], 403);
        }

        $this->context->set($tenant);
        URL::defaults(['tenant_slug' => $tenant->slug]);
        View::share('currentTenant', $tenant);

        // Controllers receive only the parameters after the slug.
        $request->route()->forgetParameter('tenant_slug');

        return $next($request);
    }
}
