<?php

namespace App\Providers;

use App\Auth\ScopedUserProvider;
use App\Http\Middleware\EnsureGodMode;
use App\Http\Middleware\EnsureShopAccess;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\ResolveTenantFromSlug;
use App\Models\Category;
use App\Models\ComboSlot;
use App\Models\ComboSlotOption;
use App\Models\Device;
use App\Models\MenuItem;
use App\Models\MenuItemRecipe;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Purchase;
use App\Models\Refund;
use App\Models\ServiceFee;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\Storefront;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\TvPoster;
use App\Models\TvScreen;
use App\Models\User;
use App\Observers\RewardCustomer;
use App\Observers\TellCustomer;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Composer\CaBundle\CaBundle;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: reset between requests and queued jobs, so a tenant never carries over.
        $this->app->scoped(TenantContext::class);

        require_once app_path('helpers.php');
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // PHP on Windows often has no list of trusted certificates, which breaks every HTTPS call.
        Http::globalOptions(['verify' => CaBundle::getSystemCaRootBundlePath()]);

        // Several tills can share one shop's internet address, so each device has its own allowance.
        RateLimiter::for('api', fn (Request $request) => [
            Limit::perMinute(1200)->by('ip:'.$request->ip()),
            Limit::perMinute(300)->by('device:'.sha1($request->bearerToken() ?? $request->ip())),
        ]);

        Order::observe([RewardCustomer::class, TellCustomer::class]);
        OnlineOrder::observe(TellCustomer::class);

        // Open screens notice these at once.
        Order::saved(fn (Order $order) => ShopPulse::changed($order->shop_id));
        OnlineOrder::saved(fn (OnlineOrder $online) => ShopPulse::changed($online->shop_id));
        Refund::created(fn (Refund $refund) => ShopPulse::changed($refund->shop_id));

        // And the TVs these. A null shop means that every shop of the brand is affected.
        foreach ([Category::class, MenuItem::class, MenuItemRecipe::class, ComboSlot::class, ComboSlotOption::class, Modifier::class, ModifierGroup::class, ServiceFee::class, TaxRate::class, TvPoster::class, TvScreen::class] as $model) {
            $tell = fn (Model $row) => $row->shop_id === null ? ShopPulse::brandChanged($row->tenant_id) : ShopPulse::menuChanged($row->shop_id);
            $model::saved($tell);
            $model::deleted($tell);
        }
        // A TV or kiosk that is disconnected or paused notices at once.
        Device::updated(fn (Device $device) => $device->shop_id && in_array($device->app, [Device::TV, 'kiosk'], true) && $device->wasChanged(['revoked_at', 'paused_at']) ? ShopPulse::menuChanged($device->shop_id) : null);
        // The kiosks are open while a till is.
        Shift::saved(fn (Shift $shift) => $shift->wasRecentlyCreated || $shift->wasChanged('status') ? ShopPulse::menuChanged($shift->shop_id) : null);
        PromoCode::saved(fn (PromoCode $promo) => ShopPulse::brandChanged($promo->tenant_id));
        Shop::saved(fn (Shop $shop) => ShopPulse::menuChanged($shop->id));
        Storefront::saved(fn (Storefront $storefront) => ShopPulse::brandChanged($storefront->tenant_id));
        Tenant::saved(fn (Tenant $tenant) => ShopPulse::brandChanged($tenant->id));

        // Short names in the ledger, so renaming a class never breaks old rows.
        Relation::enforceMorphMap([
            'order' => Order::class,
            'purchase' => Purchase::class,
            'shop' => Shop::class,
            'stock_transfer' => StockTransfer::class,
            'tenant' => Tenant::class,
            'user' => User::class,
        ]);

        Auth::provider('scoped-users', fn ($app, array $config) => new ScopedUserProvider(
            $app['hash'], $config['model'], $config['god'],
        ));

        // Livewire's update endpoint has no tenant in its URL, so these must run again there.
        Livewire::addPersistentMiddleware([
            ResolveTenantFromSlug::class,
            EnsureTenantAccess::class,
            EnsureShopAccess::class,
            EnsureGodMode::class,
        ]);
    }
}
