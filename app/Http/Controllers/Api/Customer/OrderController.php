<?php

namespace App\Http\Controllers\Api\Customer;

use App\Exceptions\PosException;
use App\Http\Controllers\Controller;
use App\Models\OnlineOrder;
use App\Payments\SimulatedGateway;
use App\Services\OnlineOrderService;
use App\Services\StoreCheckout;
use App\Support\OrderForApp;
use App\Support\TrackedOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ordering in the customer app. StoreCheckout holds the rules, together with the website. */
class OrderController extends Controller
{
    use FindsShop;

    public function __construct(private StoreCheckout $checkout) {}

    public function promo(Request $request): JsonResponse
    {
        return response()->json($this->checkout->promo($request->validate(['code' => 'required|string|max:40'])['code'], $this->customer()));
    }

    public function delivery(Request $request, int $shop): JsonResponse
    {
        $data = $request->validate(['postcode' => 'required|string|max:12'], ['postcode.required' => 'Enter your postcode.']);

        return response()->json($this->checkout->delivery($this->shop($shop), $data['postcode']));
    }

    public function price(Request $request, int $shop): JsonResponse
    {
        $data = $request->validate(StoreCheckout::basketRules() + [
            'service' => 'nullable|in:collection,delivery', 'postcode' => 'nullable|string|max:12', 'promo' => 'nullable|string|max:40', 'points' => 'nullable|integer|min:0|max:1000000',
        ]);

        return response()->json($this->checkout->price($this->shop($shop), $data, $this->customer()));
    }

    public function place(Request $request, int $shop): JsonResponse
    {
        $data = $request->validate(StoreCheckout::rules($request->input('service') === 'delivery'), StoreCheckout::messages(), StoreCheckout::attributes());
        $replaces = $request->validate(['replaces' => 'nullable|string|size:40'])['replaces'] ?? null;
        $found = $this->shop($shop);
        if (! $this->customer() && ($data['points'] ?? 0) > 0) {
            throw new PosException('Sign in to use your points.', 'signed_out', 401);
        }
        $online = $this->checkout->place($found, $data, $this->customer(), $replaces);
        $secret = $this->checkout->secret($online);

        return response()->json([
            'token' => $online->token, 'stage' => (new TrackedOrder($online))->stage(),
            'pay' => $secret === null ? null : ['gateway' => $online->payment_gateway, 'public_key' => $this->checkout->payments($found)['public_key'], 'secret' => $secret, 'amount' => $online->chargePence()],
        ]);
    }

    public function show(string $token): JsonResponse
    {
        return response()->json(OrderForApp::full(new TrackedOrder($this->checkout->checked($this->find($token)))));
    }

    /** Small, because an app that follows an order asks for it every few seconds. */
    public function status(string $token): JsonResponse
    {
        $tracked = new TrackedOrder($this->checkout->checked($this->find($token)));

        return response()->json(['key' => $tracked->key(), 'check_seconds' => OrderForApp::checkSeconds($tracked)]);
    }

    public function review(Request $request, string $token): JsonResponse
    {
        $online = $this->find($token);
        $this->checkout->review($online, $request->validate(StoreCheckout::reviewRules(), ['rating.required' => 'Choose how many stars.']));

        return $this->show($token);
    }

    public function testPayment(SimulatedGateway $gateway, string $token): JsonResponse
    {
        $this->checkout->simulatePayment($this->find($token), $gateway);

        return $this->show($token);
    }

    /** The signed-in person's last orders. */
    public function index(): JsonResponse
    {
        return response()->json(OrderForApp::list(
            $this->customer()->orders()->with(['shop', 'order', 'driver', 'review'])->whereNotNull('placed_at')->latest('placed_at')->limit(20)->get()
        ));
    }

    /** An old order as a new basket, without the dishes that are no longer sold. A guest's order needs only its token, one of an account that person. */
    public function again(OnlineOrderService $orders, string $token): JsonResponse
    {
        $online = $this->find($token);
        if ($online->customer_id !== null && $online->customer_id !== $this->customer()?->id) {
            throw $this->unknown();
        }
        $shop = $this->shop($online->shop_id);
        $items = $orders->stillForSale($shop, $online->cart);

        return response()->json(['shop_id' => $shop->id, 'postcode' => $online->postcode, 'items' => $items, 'missing' => count($online->cart) - count($items)]);
    }

    private function find(string $token): OnlineOrder
    {
        return $this->checkout->find($token) ?? throw $this->unknown();
    }

    private function unknown(): PosException
    {
        return new PosException('We cannot find that order.', 'unknown_order', 404);
    }
}
