<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\TvScreen;
use App\Services\TvMenu;
use App\Support\TvPairing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** The page a TV has open, its preview, and the way from the QR code on a TV to the shop's "TV menus" page. */
class TvController extends Controller
{
    /** Public: until a manager connects it, it only shows a code. The TV gets its menu from the API. */
    public function screen(): View
    {
        return view('tv.screen', ['version' => self::version(), 'preview' => null]);
    }

    /** The same page and drawing code with the menu already in it, so the preview is exactly what the TV shows. The middleware has checked the shop. */
    public function preview(Request $request, TenantContext $context, TvMenu $menus): View
    {
        return view('tv.screen', ['version' => self::version(), 'preview' => $menus->forScreen($context->shop(), TvScreen::findOrFail((int) $request->route('screen')))]);
    }

    /** Where the QR code leads. A TV does not know its brand yet, so somebody who is not signed in is asked for it. */
    public function connect(Request $request, TenantContext $context): View|RedirectResponse
    {
        $code = TvPairing::clean((string) $request->query('code'));
        $name = $request->query('brand');
        $tenant = $context->withoutTenant(fn () => $name === null
            ? Auth::guard('web')->user()?->tenant
            : Tenant::where('slug', Str::lower(trim(basename(rtrim((string) $name, '/')))))->first());
        if ($tenant !== null) {
            return redirect()->away($tenant->address('tv-connect').'?'.http_build_query(['code' => $code]));
        }

        return view('tv.connect', ['code' => $code, 'brand' => $name, 'shops' => null]);
    }

    public function chooseShop(Request $request): View|RedirectResponse
    {
        $code = TvPairing::clean((string) $request->query('code'));
        $shops = Auth::guard('web')->user()->accessibleShops();

        return $shops->count() === 1
            ? redirect()->route('shop.tv', ['shop' => $shops->first()->id, 'code' => $code])
            : view('tv.connect', ['code' => $code, 'brand' => null, 'shops' => $shops]);
    }

    /** Changes with every release that touches the page. A TV that sees another value loads the page again. */
    public static function version(): string
    {
        return substr(md5(implode('|', array_map(fn (string $file) => (string) @filemtime(public_path($file)), ['assets/js/usfms/tv.js', 'assets/css/tv.css', 'tv-sw.js']))), 0, 10);
    }
}
