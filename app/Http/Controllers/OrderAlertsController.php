<?php

namespace App\Http\Controllers;

use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Services\OnlineOrderService;
use App\Support\OnlineOrderAlerts;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** The new order popup, which follows shop staff to every page. */
class OrderAlertsController extends Controller
{
    public function __construct(private TenantContext $context, private OnlineOrderService $orders) {}

    public function index(): JsonResponse
    {
        $shops = $this->shops();

        return response()->json([
            // The till can be open for days, or come from the offline copy, so its own token may be old.
            'csrf' => csrf_token(),
            'pulses' => $shops->keys()->map(ShopPulse::path(...)),
            'orders' => OnlineOrderAlerts::waiting($shops->keys())->map(fn (OnlineOrder $online) => OnlineOrderAlerts::describe($online, $shops->count() > 1 ? $shops[$online->shop_id]->name : null)),
        ]);
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        $minutes = $request->validate(['minutes' => 'required|integer|min:5|max:240'])['minutes'];
        [$message, $type] = $this->orders->accept($this->find($id), Auth::guard('web')->user(), (int) $minutes)->acceptedMessage();

        return response()->json(['message' => $message, 'type' => $type]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->orders->reject($this->find($id), $request->validate(['reason' => 'required|string|max:200'])['reason']);

        return response()->json(['message' => OnlineOrder::REJECTED_MESSAGE, 'type' => 'success']);
    }

    /** Someone tapped OK on an automatically accepted order. It stops ringing on every screen. */
    public function seen(int $id): JsonResponse
    {
        $this->find($id)->markSeen();

        return response()->json(['message' => null]);
    }

    /** @return Collection<int, Shop> the shops this person works in, by id */
    private function shops(): Collection
    {
        return Auth::guard('web')->user()->accessibleShops()->keyBy('id');
    }

    private function find(int $id): OnlineOrder
    {
        $shops = $this->shops();
        $online = OnlineOrder::whereIn('shop_id', $shops->keys())->findOrFail($id);
        $this->context->setShop($shops[$online->shop_id]);

        return $online;
    }
}
