<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class SessionController extends Controller
{
    public function godLogout(): RedirectResponse
    {
        Auth::guard('god')->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('god.login');
    }

    /** Leaves a GOD login in the same browser untouched. */
    public function tenantLogout(TenantContext $context): RedirectResponse
    {
        $this->endTenantSession();

        return redirect()->route('tenant.login');
    }

    public function impersonate(int $tenant, TenantContext $context): RedirectResponse
    {
        $tenant = Tenant::findOrFail($tenant);

        if (! $tenant->is_active) {
            return back()->with('toast', 'Activate this tenant before logging in to it.');
        }

        $owner = User::where('tenant_id', $tenant->id)->where('role', UserRole::SuperAdmin)
            ->where('is_active', true)->orderBy('id')->first();

        if (! $owner) {
            return back()->with('toast', 'This tenant has no active Super Admin.');
        }

        Auth::guard('web')->login($owner);
        session()->regenerate();
        session(['impersonating' => $tenant->id]);
        Log::notice('Impersonation started', ['god' => Auth::guard('god')->id(), 'user' => $owner->id, 'tenant' => $tenant->id]);

        return redirect()->to("/{$tenant->slug}/dashboard");
    }

    public function stopImpersonating(): RedirectResponse
    {
        Log::notice('Impersonation ended', ['god' => Auth::guard('god')->id(), 'tenant' => session('impersonating')]);
        $this->endTenantSession();

        return redirect()->route('god.tenants');
    }

    /** Where each role lands after logging in. */
    public function tenantHome(): RedirectResponse
    {
        $user = Auth::guard('web')->user();

        if ($user->role === UserRole::SuperAdmin) {
            return redirect()->route('tenant.dashboard');
        }

        // Nothing on the website is for them.
        if ($user->role === UserRole::Staff) {
            return redirect()->route('tenant.my-app');
        }
        $shops = $user->accessibleShops();

        return $shops->count() === 1
            ? redirect()->route('shop.home', ['shop' => $shops->first()->id])
            : redirect()->route('tenant.choose-shop');
    }

    public function shopHome(TenantContext $context): RedirectResponse
    {
        /** @var Shop $shop */
        $shop = $context->shop();

        return redirect()->route(match (Auth::guard('web')->user()->role) {
            UserRole::Cashier => 'shop.pos',
            UserRole::Kitchen => 'shop.kitchen',
            UserRole::Driver => 'shop.deliveries',
            UserRole::Staff => 'tenant.my-app',
            default => 'shop.dashboard',
        }, ['shop' => $shop->id]);
    }

    private function endTenantSession(): void
    {
        // logoutCurrentDevice keeps the person's "remember me" on other devices,
        // which matters when the platform owner was impersonating them.
        Auth::guard('web')->logoutCurrentDevice();
        session()->forget('impersonating');
        session()->regenerate(destroy: true);
        session()->regenerateToken();
    }
}
