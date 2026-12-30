<?php

namespace App\Http\Middleware;

use App\Exceptions\PosException;
use App\Models\Device;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * For /api/v1. The token decides the brand and the shop, so neither is ever read from the request.
 * "device:pos" is for a device that works in a shop, "device:pos,setup" for one that is choosing it.
 * "device:team,person" is for the staff app, which belongs to a person and not to a shop.
 */
class AuthenticateDevice
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, ?string $app = null, string $stage = 'ready'): Response
    {
        $device = ($token = $request->bearerToken()) ? Device::findByToken($token) : null;
        if ($device === null || $device->tenant === null) {
            throw new PosException('This device is not signed in any more. Sign in again.', 'signed_out', 401);
        }
        if (! $device->tenant->is_active) {
            throw new PosException('This brand has been suspended.', 'suspended', 403);
        }

        $this->context->set($device->tenant);
        URL::defaults(['tenant_slug' => $device->tenant->slug]);
        View::share('currentTenant', $device->tenant);
        $request->attributes->set('device', $device);

        // Signing out is always possible.
        if ($app !== null) {
            $this->check($device, $app, $stage);
        }

        $device->seen($request->header('X-App-Version'));

        return $next($request);
    }

    private function check(Device $device, string $app, string $stage): void
    {
        if ($device->app !== $app) {
            throw new PosException('This app cannot do that.', 'wrong_app', 403);
        }
        if (! $device->isTrusted()) {
            throw new PosException($app === Device::TEAM ? 'Your access has ended. Ask your manager.' : 'The person who set up this device no longer has access. A manager has to sign in again.', 'no_access', 403);
        }
        if ($stage !== 'ready') {
            return;
        }
        if ($device->shop_id === null) {
            throw new PosException('Choose a shop first.', 'not_set_up', 409);
        }
        if (! $device->mayUseShop()) {
            throw new PosException('This device has no access to the shop any more.', 'no_access', 403);
        }
        $this->context->setShop($device->shop);
        // Never taken from the app, so a device cannot speak for another one.
        request()->merge(['device_id' => $device->uuid]);
    }
}
