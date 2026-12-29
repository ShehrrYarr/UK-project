<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Two small public files for each shop: one changes whenever its orders do, the other whenever its menu does. Screens that are open all day look at it
 * every few seconds and only ask for the rest when it is different. The web server answers that by itself, so
 * hundreds of screens cost almost nothing. The file holds a random word and nothing about the shop.
 */
final class ShopPulse
{
    /** Call it after any change a kitchen, till or driver should see. It waits until the change is really saved. */
    public static function changed(int $shopId): void
    {
        DB::afterCommit(fn () => self::write('pulse', $shopId));
    }

    /** The same for what the TVs in the shop show: dishes, prices, posters and settings. */
    public static function menuChanged(int $shopId): void
    {
        DB::afterCommit(fn () => self::write('menu', $shopId));
    }

    /** For what all shops of a brand share, such as its logo and VAT rates. */
    public static function brandChanged(int $tenantId): void
    {
        DB::table('shops')->where('tenant_id', $tenantId)->whereNull('deleted_at')->pluck('id')->each(fn (int $shopId) => self::menuChanged($shopId));
    }

    /** The address to look at, on whichever domain the page is open. */
    public static function path(int $shopId): string
    {
        return self::address('pulse', $shopId);
    }

    /** The full address, for the apps. */
    public static function url(int $shopId): string
    {
        return request()->getSchemeAndHttpHost().self::path($shopId);
    }

    public static function menuUrl(int $shopId): string
    {
        return request()->getSchemeAndHttpHost().self::address('menu', $shopId);
    }

    private static function address(string $what, int $shopId): string
    {
        if (! Storage::disk('public')->exists(self::file($what, $shopId))) {
            self::write($what, $shopId);
        }

        return request()->getBaseUrl().'/storage/'.self::file($what, $shopId);
    }

    private static function write(string $what, int $shopId): void
    {
        try {
            Storage::disk('public')->put(self::file($what, $shopId), bin2hex(random_bytes(8)));
        } catch (Throwable $e) {
            report($e); // never worth losing an order for; every screen also asks by itself now and then
        }
    }

    private static function file(string $what, int $shopId): string
    {
        return 'pulse/'.substr(hash_hmac('sha256', "{$what}|{$shopId}", config('app.key')), 0, 32).'.txt';
    }
}
