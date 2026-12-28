<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A small public file for each shop that changes whenever its orders do. Screens that are open all day look at it
 * every few seconds and only ask for the orders when it is different. The web server answers that by itself, so
 * hundreds of screens cost almost nothing. The file holds a random word and nothing about the orders.
 */
final class ShopPulse
{
    /** Call it after any change a kitchen, till or driver should see. It waits until the change is really saved. */
    public static function changed(int $shopId): void
    {
        DB::afterCommit(fn () => self::write($shopId));
    }

    /** The address to look at, on whichever domain the page is open. */
    public static function path(int $shopId): string
    {
        if (! Storage::disk('public')->exists(self::file($shopId))) {
            self::write($shopId);
        }

        return request()->getBaseUrl().'/storage/'.self::file($shopId);
    }

    /** The full address, for the apps. */
    public static function url(int $shopId): string
    {
        return request()->getSchemeAndHttpHost().self::path($shopId);
    }

    private static function write(int $shopId): void
    {
        try {
            Storage::disk('public')->put(self::file($shopId), bin2hex(random_bytes(8)));
        } catch (Throwable $e) {
            report($e); // never worth losing an order for; every screen also asks once a minute
        }
    }

    private static function file(int $shopId): string
    {
        return 'pulse/'.substr(hash_hmac('sha256', "pulse|{$shopId}", config('app.key')), 0, 32).'.txt';
    }
}
