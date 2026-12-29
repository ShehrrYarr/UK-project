<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\TvController as TvPages;
use App\Services\TvMenu;
use App\Support\QrCode;
use App\Support\ShopPulse;
use App\Support\TvPairing;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The TVs in a shop. They can only read, and only what every customer in the shop may see. */
class TvController extends Controller
{
    /** Seconds until a TV asks again when nothing seems to have changed. Sold-out dishes come from the stock, which has no change file. */
    private const CHECK = 300;

    private const CHECK_STOCK = 60;

    /** A code for the screen, and the token that works once a manager has entered it. */
    public function pair(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'nullable|string|max:100']);
        ['code' => $code, 'token' => $token] = TvPairing::start($data['name'] ?? 'TV');

        return response()->json([
            'code' => $code, 'token' => $token, 'minutes' => TvPairing::MINUTES,
            'qr' => QrCode::svg(route('tv.connect', ['code' => $code]), 'QR code to connect this TV'),
        ], 201);
    }

    public function menu(Request $request, TenantContext $context, TvMenu $menus): JsonResponse
    {
        $screen = $request->attributes->get('device')->tvScreen ?? throw new PosException('This TV has nothing to show any more. Connect it again.', 'signed_out', 401);
        $shop = $context->shop();
        // Read before the menu, so that a change in between is noticed the next time.
        $pulse = ShopPulse::menuUrl($shop->id);
        $menu = $menus->forScreen($shop, $screen);
        $hash = hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR));

        return response()->json([
            'hash' => $hash,
            'menu' => $request->query('hash') === $hash ? null : $menu,
            'pulse' => $pulse,
            'check' => $shop->block_out_of_stock ? self::CHECK_STOCK : self::CHECK,
            'page' => TvPages::version(),
        ])->header('Cache-Control', 'no-store');
    }
}
