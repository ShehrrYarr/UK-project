<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureGodMode
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('god')->user();

        if (! $user) {
            return redirect()->guest(url('/god/login'));
        }

        abort_unless($user->role === UserRole::God && $user->is_active, 403);

        Auth::shouldUse('god');
        $this->context->bypass();

        return $next($request);
    }
}
