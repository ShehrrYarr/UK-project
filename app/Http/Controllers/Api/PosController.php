<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\PosController as WebPosController;
use App\Models\OnlineOrder;
use App\Models\Till;
use App\Services\MenuCatalog;
use App\Services\OnlineOrderBoard;
use App\Services\OnlineOrderService;
use App\Services\OrderOverview;
use App\Support\OnlineOrderAlerts;
use App\Support\ShopPulse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The till app. Selling, shifts and refunds are exactly the web till's actions; the device's
 * token has set the brand, the shop and device_id before they run.
 */
class PosController extends WebPosController
{
    /** With ?menu_hash= of the menu the app already has, an unchanged menu is left out. */
    public function bundle(MenuCatalog $menus): JsonResponse
    {
        $data = $this->sellingData($menus);
        if (request()->query('menu_hash') === $data['menu_hash']) {
            $data['menu'] = null;
        }
        // Other tills are none of this device's business.
        $till = collect($data['tills'])->firstWhere('device_id', request()->attributes->get('device')->uuid);
        unset($data['tills'], $till['device_id']);
        $tenant = $this->context->tenant();

        return response()->json($data + [
            'till' => $till,
            'shop' => ['id' => $this->shop->id, 'name' => $this->shop->name],
            'brand' => ['name' => $tenant->name, 'slug' => $tenant->slug],
            'online_orders' => $this->shop->online_enabled && $tenant->hasOnlineOrdering(),
            'reject_reasons' => OnlineOrder::REJECT_REASONS,
            'pulse' => ShopPulse::url($this->shop->id),
        ])->header('Cache-Control', 'no-store');
    }

    /** All orders of the shop, with filters and pages. */
    public function overview(Request $request, OrderOverview $overview): JsonResponse
    {
        return response()->json($overview->page($request->validate(OrderOverview::rules())));
    }

    /** The page of online orders. onlineOrders() below is only what rings. */
    public function board(OnlineOrderBoard $board): JsonResponse
    {
        return response()->json($board->show($this->shop));
    }

    public function moveOnline(Request $request, OnlineOrderBoard $board, int $online): JsonResponse
    {
        $data = $request->validate(['cashier_id' => 'required|integer', 'to' => 'required|in:ready,collected,out,delivered']);
        $this->cashier($data['cashier_id']);

        return response()->json($board->describe($board->move($online, $data['to'])));
    }

    public function onlineOrders(): JsonResponse
    {
        return response()->json(OnlineOrderAlerts::waiting([$this->shop->id])->map(fn (OnlineOrder $online) => OnlineOrderAlerts::describe($online))->values());
    }

    public function acceptOnline(Request $request, OnlineOrderService $orders, int $online): JsonResponse
    {
        $data = $request->validate(['cashier_id' => 'required|integer', 'minutes' => 'required|integer|min:5|max:240']);
        [$message, $type] = $orders->accept(OnlineOrder::findOrFail($online), $this->cashier($data['cashier_id']), $data['minutes'])->acceptedMessage();

        return response()->json(['message' => $message, 'type' => $type]);
    }

    public function rejectOnline(Request $request, OnlineOrderService $orders, int $online): JsonResponse
    {
        $data = $request->validate(['cashier_id' => 'required|integer', 'reason' => 'required|string|max:200']);
        $this->cashier($data['cashier_id']);
        $orders->reject(OnlineOrder::findOrFail($online), $data['reason']);

        return response()->json(['message' => OnlineOrder::REJECTED_MESSAGE, 'type' => 'success']);
    }

    public function seenOnline(int $online): JsonResponse
    {
        OnlineOrder::findOrFail($online)->markSeen();

        return response()->json(['ok' => true]);
    }
}
