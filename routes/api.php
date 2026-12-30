<?php

use App\Http\Controllers\Api\Customer\AccountController;
use App\Http\Controllers\Api\Customer\OrderController;
use App\Http\Controllers\Api\Customer\StoreController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\KioskController;
use App\Http\Controllers\Api\KitchenController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TeamManageController;
use App\Http\Controllers\Api\TvController;
use Illuminate\Support\Facades\Route;

// Everything here starts with /api/v1. docs/API.md describes it for the people who build the apps.

Route::post('login', [DeviceController::class, 'login'])->middleware('throttle:20,1');
Route::post('logout', [DeviceController::class, 'logout'])->middleware('device');

// ---- Fryline POS ----
Route::prefix('pos')->group(function () {
    Route::middleware('device:pos,setup')->controller(DeviceController::class)->group(function () {
        Route::get('shops', 'shops');
        Route::post('link', 'linkTill');
    });

    Route::middleware('device:pos')->controller(PosController::class)->whereNumber(['shift', 'order', 'online'])->group(function () {
        Route::get('bundle', 'bundle');
        Route::post('pin', 'pin');
        Route::post('shifts', 'openShift');
        Route::get('shifts/{shift}', 'shift');
        Route::post('shifts/{shift}/cash', 'moveCash');
        Route::post('shifts/{shift}/close', 'closeShift');
        Route::get('orders', 'orders');
        Route::get('orders/overview', 'overview');
        Route::post('orders', 'placeOrder');
        Route::post('orders/{order}/pay', 'payOrder');
        Route::post('orders/{order}/refund', 'refundOrder');
        Route::post('orders/{order}/cancel', 'cancelOrder');
        Route::get('online-orders', 'onlineOrders');
        Route::get('online-orders/board', 'board');
        Route::post('online-orders/{online}/move', 'moveOnline');
        Route::post('online-orders/{online}/accept', 'acceptOnline');
        Route::post('online-orders/{online}/reject', 'rejectOnline');
        Route::post('online-orders/{online}/seen', 'seenOnline');
    });
});

// ---- Fryline Kitchen ----
Route::prefix('kitchen')->group(function () {
    Route::middleware('device:kitchen,setup')->controller(DeviceController::class)->group(function () {
        Route::get('shops', 'shopNames');
        Route::post('link', 'linkShop');
    });

    Route::middleware('device:kitchen')->controller(KitchenController::class)->whereNumber('order')->group(function () {
        Route::get('orders', 'orders');
        Route::post('orders/{order}/move', 'move');
        Route::post('orders/{order}/seen', 'seen');
    });
});

// ---- Fryline Kiosk ----
Route::prefix('kiosk')->group(function () {
    Route::middleware('device:kiosk,setup')->controller(DeviceController::class)->group(function () {
        Route::get('shops', 'shopNames');
        Route::post('link', 'linkShop');
    });

    Route::middleware('device:kiosk')->controller(KioskController::class)->whereUuid('order')->group(function () {
        Route::get('bundle', 'bundle');
        Route::post('price', 'price');
        Route::post('orders', 'place');
        Route::get('orders/{order}', 'show');
        Route::post('orders/{order}/cancel', 'cancel');
        Route::post('orders/{order}/test-payment', 'testPayment');
        Route::post('customer', 'startSignIn');
        Route::post('customer/state', 'signIn');
        Route::post('customer/end', 'endSignIn');
        Route::post('staff', 'staff');
        Route::post('pause', 'pause');
    });
});

// ---- Fryline Attendance, described in docs/TEAM-API.md ----
Route::prefix('team')->middleware('device:team,person')->whereNumber(['id', 'user', 'run'])->group(function () {
    Route::controller(TeamController::class)->group(function () {
        Route::get('home', 'home');
        Route::post('clock', 'clock');
        Route::post('break', 'takeBreak');
        Route::get('attendance', 'attendance');
        Route::get('shifts', 'shifts');
        Route::get('corrections', 'corrections');
        Route::post('corrections', 'askForTime');
        Route::delete('corrections/{id}', 'dropCorrection');
        Route::get('leave', 'leave');
        Route::post('leave', 'askForLeave');
        Route::delete('leave/{id}', 'dropLeave');
        Route::get('announcements', 'announcements');
        Route::post('announcements/{id}/read', 'readAnnouncement');
        Route::get('tasks', 'tasks');
        Route::post('tasks/{id}/check', 'checkTask');
        Route::post('tasks/{id}/done', 'finishTask');
        Route::post('tasks/{id}/undo', 'undoTask');
        Route::get('photos/{run}', 'photo');
        Route::get('notices', 'notices');
        Route::post('notices/read', 'readNotices');
        Route::post('password', 'password')->middleware('throttle:10,1,team-password');
    });

    Route::prefix('manage')->controller(TeamManageController::class)->group(function () {
        Route::get('today', 'today');
        Route::get('people', 'people');
        Route::get('attendance', 'attendance');
        Route::post('attendance', 'enterAttendance');
        Route::post('attendance/{id}', 'correctAttendance');
        Route::post('attendance/{id}/check', 'checkAttendance');
        Route::get('attendance/{id}/changes', 'changes');
        Route::get('timesheet', 'timesheet');
        Route::post('timesheet/approve', 'approveWeek');
        Route::post('timesheet/reopen', 'reopenWeek');
        Route::get('requests', 'requests');
        Route::post('corrections/{id}', 'decideCorrection');
        Route::post('leave/{id}', 'decideLeave');
        Route::post('phones/{user}', 'decidePhone');
        Route::delete('phones/{user}', 'forgetPhone');
        Route::get('plan', 'plan');
        Route::post('plan/publish', 'publishPlan');
        Route::post('plan/copy', 'copyPlan');
        Route::post('shifts', 'saveShift');
        Route::post('shifts/{id}', 'saveShift');
        Route::delete('shifts/{id}', 'deleteShift');
        Route::get('announcements', 'announcements');
        Route::post('announcements', 'saveAnnouncement');
        Route::post('announcements/{id}', 'saveAnnouncement');
        Route::delete('announcements/{id}', 'deleteAnnouncement');
        Route::get('tasks', 'tasks');
        Route::post('tasks', 'saveTask');
        Route::post('tasks/{id}', 'saveTask');
        Route::delete('tasks/{id}', 'deleteTask');
        Route::get('site', 'site');
        Route::post('site', 'saveSite');
        Route::post('site/new-code', 'newCode');
    });
});

// ---- The customer app: /api/v1/store/{brand}/... ----
// Each limit counts on its own (the third part), so following an order never uses up someone's tries to sign in.
Route::prefix('store/{brand}')->where(['token' => '[A-Za-z0-9]{40}'])->whereNumber(['shop', 'address'])->group(function () {
    Route::middleware('store')->group(function () {
        Route::controller(StoreController::class)->group(function () {
            Route::get('/', 'home');
            Route::post('shops-near', 'near')->middleware('throttle:40,1,app-postcode');
            Route::get('shops/{shop}/menu', 'menu');
        });

        Route::controller(OrderController::class)->group(function () {
            Route::post('promo', 'promo')->middleware('throttle:15,1,app-promo');
            Route::post('shops/{shop}/delivery', 'delivery')->middleware('throttle:40,1,app-postcode');
            Route::post('shops/{shop}/price', 'price')->middleware('throttle:120,1,app-price');
            Route::post('shops/{shop}/orders', 'place')->middleware('throttle:30,1,app-order');
            Route::get('orders/{token}', 'show');
            Route::get('orders/{token}/status', 'status');
            Route::post('orders/{token}/review', 'review')->middleware('throttle:20,1,app-review');
            Route::post('orders/{token}/again', 'again')->middleware('throttle:30,1,app-again');
            Route::post('orders/{token}/test-payment', 'testPayment')->middleware('throttle:30,1,app-order');
        });

        Route::prefix('account')->controller(AccountController::class)->group(function () {
            Route::post('login', 'login')->middleware('throttle:20,1,app-login');
            Route::post('register', 'register')->middleware('throttle:20,1,app-register');
            Route::post('forgot', 'forgot')->middleware('throttle:5,1,app-forgot');
        });
    });

    Route::middleware('store:customer')->group(function () {
        Route::get('orders', [OrderController::class, 'index']);

        Route::prefix('account')->controller(AccountController::class)->group(function () {
            Route::get('/', 'show');
            Route::post('logout', 'logout');
            Route::delete('addresses/{address}', 'deleteAddress');
            Route::middleware('throttle:20,1,app-account')->group(function () {
                Route::post('details', 'update');
                Route::post('password', 'password');
                Route::post('delete', 'delete');
            });
        });
    });
});

// ---- Fryline TV Menu ----
Route::prefix('tv')->controller(TvController::class)->group(function () {
    Route::post('pair', 'pair')->middleware('throttle:30,1');
    Route::get('menu', 'menu')->middleware('device:tv');
});
