<?php

use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\EnsureGodMode;
use App\Http\Middleware\EnsureShopAccess;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\OpenStoreForApp;
use App\Http\Middleware\ResolveTenantFromSlug;
use App\Http\Middleware\ServeBrandDomain;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(ServeBrandDomain::class);

        // Signed by the sender instead.
        $middleware->validateCsrfTokens(except: ['*/stripe/webhook/*', '*/uber/webhook']);

        $middleware->alias([
            'device' => AuthenticateDevice::class,
            'god' => EnsureGodMode::class,
            'store' => OpenStoreForApp::class,
            'tenant' => ResolveTenantFromSlug::class,
            'tenant.access' => EnsureTenantAccess::class,
            'shop.access' => EnsureShopAccess::class,
        ]);

        $middleware->throttleApi();

        // The tenant must be known before route models are looked up; otherwise
        // binding could not be limited to that tenant's records.
        foreach ([ResolveTenantFromSlug::class, EnsureGodMode::class, EnsureTenantAccess::class] as $class) {
            $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: $class);
        }
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // An app cannot read an error page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
