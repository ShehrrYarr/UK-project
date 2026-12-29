<?php

use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\KitchenController;
use App\Http\Controllers\Api\PosController;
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
        Route::post('orders', 'placeOrder');
        Route::post('orders/{order}/pay', 'payOrder');
        Route::post('orders/{order}/refund', 'refundOrder');
        Route::post('orders/{order}/cancel', 'cancelOrder');
        Route::get('online-orders', 'onlineOrders');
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

// ---- Fryline TV Menu ----
Route::prefix('tv')->controller(TvController::class)->group(function () {
    Route::post('pair', 'pair')->middleware('throttle:30,1');
    Route::get('menu', 'menu')->middleware('device:tv');
});
