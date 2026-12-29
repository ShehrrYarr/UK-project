<?php

namespace App\Http\Controllers;

use App\Couriers\UberDirect;
use App\Exceptions\PosException;
use App\Http\Controllers\Concerns\ServesStorefront;
use App\Models\Integration;
use App\Models\OnlineOrder;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\StripeAccount;
use App\Payments\SimulatedGateway;
use App\Payments\StripeGateway;
use App\Services\CheckoutRewards;
use App\Services\DeliveryService;
use App\Services\OnlineOrderService;
use App\Services\StoreCheckout;
use App\Support\CurrentCustomer;
use App\Support\Postcode;
use App\Support\StoreVisit;
use App\Support\TrackedOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Checkout, card payment and the page where a customer follows their order. */
class StoreCheckoutController extends Controller
{
    use ServesStorefront;

    public function __construct(private StoreVisit $visit, private StoreCheckout $checkout, private OnlineOrderService $orders, private CurrentCustomer $current) {}

    public function page(): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $page = $this->storePage();
        if (! $page->shop) {
            return redirect()->route('store.menu');
        }
        $customer = $this->current->get();

        return $this->private(response()->view('store.checkout', ['s' => $page, 'customer' => $customer, 'checkout' => $this->checkout->payments($page->shop) + [
            'url' => route('store.checkout.place'), 'delivery_url' => route('store.checkout.delivery'), 'shop_id' => $page->shop->id, 'postcode' => $this->visit->postcode(),
            'promo_url' => PromoCode::where('is_active', true)->exists() ? route('store.checkout.promo') : null, 'keep' => CheckoutRewards::KEEP_PENCE,
            'points' => $this->checkout->points($customer),
            'customer' => $customer ? ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone, 'email' => $customer->email] : null,
            'addresses' => $customer ? $customer->addresses()->latest('updated_at')->limit(5)->get(['id', 'address_line1', 'address_line2', 'town', 'postcode', 'delivery_notes']) : [],
        ]]));
    }

    /** Whether a promo code works, so the checkout can show the new total. place() checks it again. */
    public function promo(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);

        return response()->json($this->checkout->promo($request->validate(['code' => 'required|string|max:40'])['code'], $this->current->get()));
    }

    /** Whether the chosen shop delivers to a postcode, and for how much. place() checks it again. */
    public function delivery(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['shop_id' => 'required|integer', 'postcode' => 'required|string|max:12'], ['postcode.required' => 'Enter your postcode.']);

        return response()->json($this->checkout->delivery($this->chosen($data['shop_id']), $data['postcode']));
    }

    public function place(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['shop_id' => 'required|integer'] + StoreCheckout::rules($request->input('service') === 'delivery'), StoreCheckout::messages(), StoreCheckout::attributes());

        $shop = $this->chosen($data['shop_id']);
        $customer = $this->current->get();
        if (! $customer && ($data['points'] ?? 0) > 0) {
            throw new PosException('You have been logged out. Reload the page and log in to use your points.', 'menu_changed', 409);
        }
        $online = $this->checkout->place($shop, $data, $customer, $this->visit->lastToken());
        $this->visit->remember($online);

        return response()->json(['token' => $online->token, 'track' => route('store.order', ['token' => $online->token]), 'secret' => $this->checkout->toPay($online)['secret'] ?? null]);
    }

    public function track(string $token): Response
    {
        $online = $this->checkout->checked($this->find($token));

        return $this->private(response()->view('store.order', ['s' => $this->storePage(), 'o' => new TrackedOrder($online)]));
    }

    public function review(Request $request, string $token): RedirectResponse
    {
        $online = $this->find($token);
        $this->checkout->review($online, $request->validate(StoreCheckout::reviewRules(), ['rating.required' => 'Choose how many stars.']));

        return redirect()->route('store.order', ['token' => $token]);
    }

    /** The page reloads itself when the key changes. */
    public function status(string $token): JsonResponse
    {
        return response()->json(['key' => (new TrackedOrder($this->checkout->checked($this->find($token))))->key()])->header('Cache-Control', 'no-store');
    }

    /** Development and the demo brand only: plays the part of the customer's bank. */
    public function simulatePayment(SimulatedGateway $gateway, string $token): JsonResponse
    {
        $this->checkout->simulatePayment($this->find($token), $gateway);

        return response()->json(['ok' => true]);
    }

    /** Stripe tells us about a payment even when the customer has closed the page. */
    public function stripeWebhook(Request $request, int $account): JsonResponse
    {
        $account = StripeAccount::findOrFail($account);
        abort_unless(StripeGateway::signatureIsValid($request->getContent(), (string) $request->header('Stripe-Signature'), $account->credentials['webhook_secret'] ?? ''), 400);

        $ref = $request->json('data.object.id');
        if ($request->json('type') === 'payment_intent.amount_capturable_updated' && is_string($ref)
            && $online = $account->onlineOrders()->where('payment_ref', $ref)->first()) {
            // The message only says where to look; what was paid comes from Stripe itself.
            $this->orders->confirmPayment($online);
        }

        return response()->json(['received' => true]);
    }

    public function uberWebhook(Request $request, DeliveryService $deliveries): JsonResponse
    {
        $key = Integration::where('provider', 'uber')->first()?->credentials['signing_key'] ?? '';
        abort_unless(UberDirect::signatureIsValid($request->getContent(), (string) $request->header('X-Uber-Signature'), $key), 400);

        $data = $request->json('data');
        if ($request->json('kind') === 'event.delivery_status' && is_string($data['id'] ?? null) && is_string($data['status'] ?? null)
            && $online = OnlineOrder::where('courier', 'uber')->where('courier_ref', $data['id'])->first()) {
            $deliveries->update($online, UberDirect::read($data));
        }

        return response()->json(['received' => true]);
    }

    private function find(string $token): OnlineOrder
    {
        return $this->checkout->find($token) ?? abort(404);
    }

    private function chosen(int $shopId): Shop
    {
        $shop = $this->visit->shop();
        if ($shop?->id !== $shopId) {
            // Changed in another tab: the basket on this page belongs to another shop.
            throw new PosException('You changed your shop in another tab. Reload this page to continue.', 'shop_changed', 409);
        }

        return $shop;
    }
}
