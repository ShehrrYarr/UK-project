<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** Decides what the sidebar and top bar show for the current panel and role. */
class Navigation
{
    public function __construct(private TenantContext $context) {}

    /** @return array<string, mixed> */
    public function build(): array
    {
        $tenant = $this->context->tenant();

        return $tenant ? $this->tenantPanel($tenant, Auth::guard('web')->user()) : $this->godPanel();
    }

    /** @return array<string, mixed> */
    private function godPanel(): array
    {
        return [
            'panel' => 'shell-god',
            'brand' => config('app.name'),
            'logo' => null,
            'user' => Auth::guard('god')->user(),
            'home' => route('god.dashboard'),
            'logout' => route('god.logout'),
            'impersonating' => false,
            'alerts' => null,
            'shop' => null,
            'shops' => new Collection,
            'items' => ['Platform' => [
                ['Dashboard', 'ri-dashboard-line', route('god.dashboard')],
                ['Tenants', 'ri-building-line', route('god.tenants')],
                ['Plans', 'ri-price-tag-3-line', route('god.plans')],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function tenantPanel(Tenant $tenant, User $user): array
    {
        $shop = $this->context->shop();
        $isOwner = $user->role === UserRole::SuperAdmin;

        return [
            'panel' => "shell-{$tenant->id}-".($shop->id ?? 'head-office'),
            'brand' => $tenant->name,
            'logo' => $tenant->logoUrl(),
            'user' => $user,
            'home' => route('tenant.home'),
            'logout' => route('tenant.logout'),
            'impersonating' => session('impersonating') === $tenant->id && Auth::guard('god')->check(),
            'shop' => $shop,
            'shops' => $user->accessibleShops(),
            // The new order popup is for the people who work in the shop.
            'alerts' => in_array($user->role, [UserRole::ShopAdmin, UserRole::Cashier], true) && $tenant->hasOnlineOrdering() ? parse_url(route('tenant.order-alerts'), PHP_URL_PATH) : null,
            'items' => $shop ? $this->shopItems($shop, $user, $isOwner) : $this->headOfficeItems($user, $isOwner),
        ];
    }

    /** @return array<string, list<array{string, string, string}>> */
    private function headOfficeItems(User $user, bool $isOwner): array
    {
        $shops = $user->accessibleShops()
            ->map(fn (Shop $shop) => [$shop->name, 'ri-store-2-line', route('shop.home', ['shop' => $shop->id])])->all();

        if (! $isOwner) {
            return $user->role === UserRole::Staff ? [] : ['My shops' => $shops];
        }

        return [
            'Head office' => [
                ['Dashboard', 'ri-dashboard-line', route('tenant.dashboard')],
                ['Reports', 'ri-bar-chart-2-line', route('tenant.reports')],
            ],
            'Stock' => [
                ['Ingredients', 'ri-leaf-line', route('tenant.ingredients')],
                ['Warehouse', 'ri-archive-line', route('tenant.warehouse')],
                ['Purchases', 'ri-shopping-cart-line', route('tenant.purchases')],
                ['Transfers', 'ri-truck-line', route('tenant.transfers')],
                ['Suppliers', 'ri-contacts-line', route('tenant.suppliers')],
            ],
            ...$this->context->tenant()->hasOnlineOrdering() ? ['Online customers' => [
                ['Promo codes', 'ri-coupon-3-line', route('tenant.promo-codes')],
                ['Loyalty points', 'ri-vip-crown-line', route('tenant.loyalty')],
                ['Reviews', 'ri-star-line', route('tenant.reviews')],
            ]] : [],
            'Team' => [
                ['Attendance', 'ri-time-line', route('tenant.attendance')],
                ['Announcements', 'ri-megaphone-line', route('tenant.announcements')],
            ],
            'Business' => [
                ['Shops', 'ri-store-2-line', route('tenant.shops')],
                ['Staff', 'ri-team-line', route('tenant.staff')],
                ['Taxes and fees', 'ri-percent-line', route('tenant.taxes')],
                ['Settings', 'ri-settings-3-line', route('tenant.settings')],
            ],
            'Open a shop' => $shops,
        ];
    }

    /** @return array<string, list<array{string, string, string}>> */
    private function shopItems(Shop $shop, User $user, bool $isOwner): array
    {
        $to = fn (string $name) => route("shop.{$name}", ['shop' => $shop->id]);
        if ($user->role === UserRole::Staff) {
            return [];
        }
        if ($user->role === UserRole::Driver) {
            return ['Service' => [['Deliveries', 'ri-e-bike-2-line', $to('deliveries')]]];
        }
        $service = [];

        if ($user->role !== UserRole::Kitchen) {
            $service[] = ['POS', 'ri-computer-line', $to('pos')];
        }
        if ($user->role !== UserRole::Kitchen && $this->context->tenant()->hasOnlineOrdering()) {
            $service[] = ['Online orders', 'ri-shopping-bag-3-line', $to('online-orders')];
        }
        $service[] = ['Kitchen', 'ri-restaurant-line', $to('kitchen')];

        $items = ['Service' => $service];

        if (in_array($user->role, [UserRole::ShopAdmin, UserRole::SuperAdmin], true)) {
            $items['Service'][] = ['Orders', 'ri-file-list-3-line', $to('orders')];
            $items['Service'][] = ['Shifts', 'ri-safe-2-line', $to('shifts')];
            $items = ['Overview' => [['Dashboard', 'ri-dashboard-line', $to('dashboard')]]] + $items + [
                'Menu' => [
                    ['Menu items', 'ri-restaurant-2-line', $to('menu')],
                    ...($this->context->tenant()->hasOnlineOrdering() ? [['Highlights', 'ri-star-line', $to('highlights')]] : []),
                    ['TV menus', 'ri-tv-2-line', $to('tv')],
                    ['Modifiers', 'ri-list-settings-line', $to('modifiers')],
                    ['Discounts', 'ri-coupon-3-line', $to('discounts')],
                ],
                'Stock' => [
                    ['Shop stock', 'ri-archive-line', $to('stock')],
                    ['Transfers', 'ri-truck-line', $to('transfers')],
                ],
                'Team' => [
                    ['Attendance', 'ri-time-line', $to('attendance')],
                    ['Weekly plan', 'ri-calendar-schedule-line', $to('plan')],
                    ['Tasks', 'ri-checkbox-multiple-line', $to('tasks')],
                    ['Announcements', 'ri-megaphone-line', $to('announcements')],
                    ['Clock-in code', 'ri-qr-code-line', $to('clock-code')],
                ],
                'Set up' => [
                    ...($this->context->tenant()->hasOnlineOrdering() ? [['Online ordering', 'ri-global-line', $to('online')]] : []),
                    ['Staff', 'ri-team-line', $to('staff')],
                    ['Taxes and fees', 'ri-percent-line', $to('taxes')],
                    ['Tills and settings', 'ri-settings-3-line', $to('settings')],
                ],
            ];
        }

        if ($isOwner) {
            $items['Head office'] = [['Back to head office', 'ri-arrow-left-line', route('tenant.dashboard')]];
        }

        return $items;
    }
}
