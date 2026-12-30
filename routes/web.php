<?php

use App\Http\Controllers\Api\StoreLinkController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\OrderAlertsController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StoreAccountController;
use App\Http\Controllers\StoreCheckoutController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\StoreKioskController;
use App\Http\Controllers\TeamPagesController;
use App\Http\Controllers\TvController;
use App\Support\DemoLogins;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

// ---- The platform's own front page, with the demo ----
Route::get('/', [DemoController::class, 'page'])->name('landing');
Route::post('demo/{role}', [DemoController::class, 'login'])->name('demo.login')->whereIn('role', array_keys(DemoLogins::ALL))->middleware('throttle:30,1');

// Herozi demo pages, kept as a developer reference. Never available outside local.
if (app()->environment('local')) {
    Route::get('/_template', fn () => redirect('/_template/index'));
    Route::get('/_template/{page}', [DashboardController::class, 'index'])->where('page', '[A-Za-z0-9\-]+');
}

// ---- GOD Mode ----
Route::prefix('god')->name('god.')->group(function () {
    Volt::route('login', 'god.login')->name('login');

    Route::middleware('god')->group(function () {
        Route::get('/', fn () => redirect('/god/dashboard'));
        Volt::route('dashboard', 'god.dashboard')->name('dashboard');
        Volt::route('tenants', 'god.tenants')->name('tenants');
        Volt::route('plans', 'god.plans')->name('plans');
        Route::post('tenants/{tenant}/impersonate', [SessionController::class, 'impersonate'])->name('impersonate')->whereNumber('tenant');
        Route::post('impersonation/exit', [SessionController::class, 'stopImpersonating'])->name('impersonate.exit');
        Route::post('logout', [SessionController::class, 'godLogout'])->name('logout');
    });
});

// The apps ask this about the store link the owner enters. Outside the group below, because it needs no session and
// must answer on the platform as well once the brand has its own domain.
Route::get('{tenant_slug}/app.json', StoreLinkController::class)->name('store-link')->withoutMiddleware('web')->middleware('throttle:60,1');

// ---- TVs in the shops ----
// The page a TV has open. No session: it must never expire, and a TV has a token of its own.
Route::get('tv', [TvController::class, 'screen'])->name('tv')->withoutMiddleware('web');
Route::get('tv/connect', [TvController::class, 'connect'])->name('tv.connect')->middleware('throttle:30,1');

// ---- Tenants: /{tenant_slug}/... ----
Route::prefix('{tenant_slug}')->middleware('tenant')->group(function () {
    Volt::route('login', 'tenant.login')->name('tenant.login');

    // Customers. The brand's address opens its storefront.
    Route::controller(StoreController::class)->name('store.')->group(function () {
        Route::get('/', 'front')->name('home');
        Route::get('menu/{shop?}', 'menu')->name('menu')->whereNumber('shop');
        Route::get('info/{page}', 'legal')->name('legal')->whereIn('page', ['privacy', 'terms']);
        Route::middleware('throttle:40,1')->group(function () {
            Route::post('shops-near', 'near')->name('near');
            Route::post('choose-shop-online', 'choose')->name('choose');
        });
        Route::get('store-preview/{page?}', 'preview')->name('preview')->whereIn('page', ['front', 'menu'])->middleware('tenant.access:super_admin');
    });

    Route::controller(StoreCheckoutController::class)->group(function () {
        Route::get('checkout', 'page')->name('store.checkout');
        Route::post('checkout/promo', 'promo')->name('store.checkout.promo')->middleware('throttle:15,1');
        Route::post('checkout/delivery', 'delivery')->name('store.checkout.delivery')->middleware('throttle:40,1');
        Route::post('checkout', 'place')->name('store.checkout.place')->middleware('throttle:30,1');
        Route::middleware('throttle:60,1')->where(['token' => '[A-Za-z0-9]{40}'])->group(function () {
            Route::get('order/{token}', 'track')->name('store.order');
            Route::get('order/{token}/status', 'status')->name('store.order.status');
            Route::post('order/{token}/review', 'review')->name('store.order.review');
            Route::post('order/{token}/test-payment', 'simulatePayment')->name('store.order.simulate');
        });
        Route::post('stripe/webhook/{account}', 'stripeWebhook')->name('store.stripe.webhook')->whereNumber('account');
        Route::post('uber/webhook', 'uberWebhook')->name('store.uber.webhook');
    });

    // From the QR code or NFC sticker for attendance, when it is opened without the staff app.
    Route::get('clock/{code}', [TeamPagesController::class, 'code'])->name('team.code')->where('code', '[A-Za-z0-9]{32}');

    // From the QR code on a kiosk.
    Route::prefix('kiosk/{code}')->controller(StoreKioskController::class)->where(['code' => '[A-Za-z0-9]{32}'])->middleware('throttle:60,1,store-kiosk')->group(function () {
        Route::get('/', 'show')->name('store.kiosk');
        Route::post('/', 'confirm');
    });

    Route::prefix('account')->controller(StoreAccountController::class)->name('store.')->group(function () {
        Route::get('/', 'show')->name('account');
        foreach (['login', 'register', 'forgot'] as $form) {
            Route::get($form, 'form')->name($form)->defaults('form', $form);
        }
        Route::get('reset/{token}', 'resetForm')->name('reset')->where('token', '[0-9a-f-]{70,120}');
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('login', 'login');
            Route::post('register', 'register');
            Route::post('reset/{token}', 'reset')->where('token', '[0-9a-f-]{70,120}');
            Route::post('details', 'update')->name('account.update');
            Route::post('password', 'updatePassword')->name('account.password');
            Route::post('delete', 'delete')->name('account.delete');
            Route::post('orders/{token}/again', 'again')->name('account.again')->where('token', '[A-Za-z0-9]{40}');
            Route::post('addresses/{address}/delete', 'deleteAddress')->name('account.address.delete')->whereNumber('address');
        });
        Route::post('forgot', 'sendReset')->middleware('throttle:5,1');
        Route::post('logout', 'logout')->name('logout');
    });

    Route::middleware('tenant.access')->name('tenant.')->group(function () {
        Route::get('home', [SessionController::class, 'tenantHome'])->name('home');
        Volt::route('choose-shop', 'tenant.choose-shop')->name('choose-shop');
        Route::get('my-app', [TeamPagesController::class, 'myApp'])->name('my-app');
        Route::post('logout', [SessionController::class, 'tenantLogout'])->name('logout');
    });

    Route::middleware('tenant.access:shop_admin,cashier')->prefix('order-alerts')->controller(OrderAlertsController::class)->name('tenant.order-alerts')->whereNumber('id')->group(function () {
        Route::get('/', 'index');
        Route::post('{id}/accept', 'accept')->name('.accept');
        Route::post('{id}/reject', 'reject')->name('.reject');
        Route::post('{id}/seen', 'seen')->name('.seen');
    });

    Route::middleware('tenant.access:super_admin')->name('tenant.')->group(function () {
        foreach (['dashboard', 'shops', 'staff', 'taxes', 'suppliers', 'ingredients', 'warehouse', 'purchases', 'transfers', 'reports', 'settings', 'promo-codes', 'loyalty', 'reviews', 'attendance', 'announcements'] as $page) {
            Volt::route($page, "tenant.{$page}")->name($page);
        }
        Volt::route('purchases/{purchase}', 'tenant.purchase-form')->name('purchase')->where('purchase', 'new|[0-9]+');
        Volt::route('transfers/{transfer}', 'tenant.transfer-form')->name('transfer')->where('transfer', 'new|[0-9]+');
    });

    Route::get('tv-connect', [TvController::class, 'chooseShop'])->name('tenant.tv-connect')->middleware('tenant.access:super_admin,shop_admin');

    // ---- One shop: /{tenant_slug}/shops/{shop}/... ----
    Route::prefix('shops/{shop}')->whereNumber('shop')->name('shop.')->middleware(['tenant.access', 'shop.access'])->group(function () {
        Route::get('/', [SessionController::class, 'shopHome'])->name('home');

        Route::middleware('tenant.access:super_admin,shop_admin')->group(function () {
            foreach (['dashboard', 'menu', 'highlights', 'modifiers', 'discounts', 'stock', 'transfers', 'orders', 'shifts', 'staff', 'settings'] as $page) {
                Volt::route($page, "shop.{$page}")->name($page);
            }
            foreach (['attendance', 'plan', 'tasks', 'clock-code'] as $page) {
                Volt::route($page, "shop.team.{$page}")->name($page);
            }
            Volt::route('announcements', 'tenant.announcements')->name('announcements');
            Route::controller(TeamPagesController::class)->group(function () {
                Route::get('clock-code/print', 'poster')->name('clock-code.print');
                Route::get('attendance/download', 'download')->name('attendance.download');
                Route::get('tasks/photos/{run}', 'photo')->name('tasks.photo')->whereNumber('run');
            });
            Volt::route('taxes', 'tenant.taxes')->name('taxes');
            Volt::route('online', 'shop.online')->name('online');
            Volt::route('tv', 'shop.tv')->name('tv');
            Route::get('tv/{screen}/preview', [TvController::class, 'preview'])->name('tv.preview')->whereNumber('screen');
            Volt::route('menu/{item}', 'shop.menu-item')->name('menu-item')->where('item', 'new|[0-9]+');
        });

        Route::middleware('tenant.access:super_admin,shop_admin,cashier')->controller(PosController::class)->group(function () {
            Route::get('pos', 'page')->name('pos');
            Route::prefix('pos')->name('pos.')->group(function () {
                Route::get('bundle', 'bundle')->name('bundle');
                Route::post('till', 'linkTill');
                Route::post('pin', 'pin');
                Route::post('shifts', 'openShift');
                Route::get('shifts/{shift}', 'shift')->whereNumber('shift');
                Route::post('shifts/{shift}/cash', 'moveCash')->whereNumber('shift');
                Route::post('shifts/{shift}/close', 'closeShift')->whereNumber('shift');
                Route::get('online', 'onlineWaiting');
                Route::get('orders', 'orders');
                Route::post('orders', 'placeOrder');
                Route::post('orders/{order}/pay', 'payOrder')->whereNumber('order');
                Route::post('orders/{order}/refund', 'refundOrder')->whereNumber('order');
                Route::post('orders/{order}/cancel', 'cancelOrder')->whereNumber('order');
            });
        });
        Volt::route('online-orders', 'shop.online-orders')->name('online-orders')->middleware('tenant.access:super_admin,shop_admin,cashier');
        Volt::route('kitchen', 'shop.kitchen')->name('kitchen')->middleware('tenant.access:super_admin,shop_admin,cashier,kitchen');
        Volt::route('deliveries', 'shop.deliveries')->name('deliveries')->middleware('tenant.access:driver');
    });
});
