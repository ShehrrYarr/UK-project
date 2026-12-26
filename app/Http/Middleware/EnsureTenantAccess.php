<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantAccess
{
    public function __construct(private TenantContext $context) {}

    /** @param  string  ...$roles  allowed roles; none means any tenant user */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $tenant = $this->context->tenant();
        abort_if($tenant === null, 404);

        $user = Auth::guard('web')->user();

        if (! $user) {
            // The till must see that it is logged out, not follow a redirect to a web page.
            abort_if($request->expectsJson() && ! $request->hasHeader('X-Livewire'), 401);

            return redirect()->guest(url("/{$tenant->slug}/login"));
        }

        abort_unless($user->tenant_id === $tenant->id, 403);
        abort_unless($user->is_active, 403, 'Your account has been deactivated.');
        abort_if($roles !== [] && ! in_array($user->role->value, $roles, true), 403);

        return $next($request);
    }
}
