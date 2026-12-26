<?php

namespace App\Http\Controllers;

use App\Couriers\UberDirect;
use App\Enums\OnlineOrderState;
use App\Exceptions\PosException;
use App\Exceptions\PostcodeLookupFailed;
use App\Models\Integration;
use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Models\Storefront;
use App\Payments\GatewayFactory;
use App\Payments\PaymentFailed;
use App\Payments\SimulatedGateway;
use App\Payments\StripeGateway;
use App\Services\DeliveryQuoter;
use App\Services\DeliveryService;
use App\Services\OnlineMenu;
use App\Services\OnlineOrderService;
use App\Services\ShopFinder;
use App\Support\StorePage;
use App\Support\StoreVisit;
use App\Support\TrackedOrder;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Checkout, card payment and the page where a customer follows their order. */
class StoreCheckoutController extends Controller
{
    public function __construct(private TenantContext $context, private StoreVisit $visit, private OnlineOrderService $orders, private GatewayFactory $gateways) {}

    public function callAction($method, $parameters)
    {
        unset($parameters['tenant_slug']);

        return $this->{$method}(...$parameters);
    }

    public function page(): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $page = $this->storePage();
        if (! $page->shop) {
            return redirect()->route('store.menu');
        }
        $gateway = $this->gateways->current();
        $delivery = $this->visit->service() === 'delivery';

        return $this->private(response()->view('store.checkout', ['s' => $page, 'checkout' => [
            'gateway' => $gateway?->name(), 'public_key' => $gateway?->publicKey(),
            'in_person' => $delivery ? $page->shop->pay_on_delivery : $page->shop->pay_on_collection,
            'url' => route('store.checkout.place'), 'shop_id' => $page->shop->id, 'service' => $this->visit->service(),
        ]]));
    }

    public function place(Request $request, DeliveryQuoter $quoter): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $delivery = $request->input('service') === 'delivery';
        $data = $request->validate([
            'uuid' => 'required|uuid', 'shop_id' => 'required|integer', 'service' => 'required|in:collection,delivery',
            'payment' => 'required|in:card,in_person', 'total' => 'required|integer|min:0', 'tip' => 'nullable|integer|min:0|max:5000',
            'name' => 'required|string|max:100', 'phone' => ['required', 'regex:/^\+?[0-9 ()-]{10,20}$/'], 'email' => 'required|email|max:255', 'notes' => 'nullable|string|max:300',
            'items' => 'required|array|min:1|max:50',
            'items.*.item_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:99', 'items.*.notes' => 'nullable|string|max:255',
            'items.*.modifiers' => 'array|max:50', 'items.*.modifiers.*' => 'integer',
            'items.*.choices' => 'array|max:20', 'items.*.choices.*.slot_id' => 'required|integer', 'items.*.choices.*.item_id' => 'required|integer',
            'items.*.choices.*.modifiers' => 'array|max:50', 'items.*.choices.*.modifiers.*' => 'integer',
        ] + ($delivery ? [
            'address_line1' => 'required|string|max:255', 'address_line2' => 'nullable|string|max:255', 'town' => 'required|string|max:100', 'delivery_notes' => 'nullable|string|max:255',
        ] : []), ['phone.regex' => 'Enter a phone number we can call, such as 07700 900123.'], ['address_line1' => 'address', 'name' => 'name']);

        $shop = $this->visit->shop();
        if (! $shop || $shop->id !== $data['shop_id'] || $this->visit->service() !== $data['service']) {
            // Changed in another tab: the basket on this page belongs to another shop.
            throw new PosException('You changed your shop in another tab. Reload this page to continue.', 'shop_changed', 409);
        }

        $online = $this->orders->create($shop, $data, $delivery ? $this->quote($shop, $quoter) : null);
        $this->visit->remember($online);

        return response()->json([
            'token' => $online->token, 'track' => route('store.order', ['token' => $online->token]),
            'secret' => $online->state === OnlineOrderState::AwaitingPayment ? $this->secret($online) : null,
        ]);
    }

    public function track(string $token): Response
    {
        $online = $this->checked($this->find($token));

        return $this->private(response()->view('store.order', ['s' => $this->storePage(), 'o' => new TrackedOrder($online)]));
    }

    /** The page reloads itself when the key changes. */
    public function status(string $token): JsonResponse
    {
        return response()->json(['key' => (new TrackedOrder($this->checked($this->find($token))))->key()])->header('Cache-Control', 'no-store');
    }

    /** Development only: plays the part of the customer's bank. */
    public function simulatePayment(SimulatedGateway $gateway, string $token): JsonResponse
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        $online = $this->find($token);
        abort_unless($online->payment_gateway === 'simulated' && $online->payment_ref !== null, 404);
        if ($online->payment_state === 'pending') {
            $gateway->authorise($online->payment_ref);
        }
        $this->orders->confirmPayment($online);

        return response()->json(['ok' => true]);
    }

    /** Stripe tells us about a payment even when the customer has closed the page. */
    public function stripeWebhook(Request $request): JsonResponse
    {
        $secret = Integration::where('provider', 'stripe')->first()?->credentials['webhook_secret'] ?? '';
        abort_unless(StripeGateway::signatureIsValid($request->getContent(), (string) $request->header('Stripe-Signature'), $secret), 400);

        $ref = $request->json('data.object.id');
        if ($request->json('type') === 'payment_intent.amount_capturable_updated' && is_string($ref)
            && $online = OnlineOrder::where('payment_gateway', 'stripe')->where('payment_ref', $ref)->first()) {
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
        return OnlineOrder::with(['shop', 'order', 'driver'])->where('token', $token)->firstOrFail();
    }

    private function checked(OnlineOrder $online): OnlineOrder
    {
        try {
            return $this->orders->confirmPayment($online)->load(['shop', 'order', 'driver']);
        } catch (PaymentFailed $e) {
            report($e);

            return $online;
        }
    }

    private function secret(OnlineOrder $online): ?string
    {
        try {
            return $this->gateways->named($online->payment_gateway)->find($online->payment_ref ?? '')['secret'];
        } catch (PaymentFailed $e) {
            report($e);
            throw new PosException('Card payments are not working right now. Please try again in a moment.', 'payment_failed', 502);
        }
    }

    /** @return array{fee: int, min_order: int, postcode: string, lat: ?float, lng: ?float} */
    private function quote(Shop $shop, DeliveryQuoter $quoter): array
    {
        $postcode = (string) $this->visit->postcode();
        try {
            $quote = $quoter->quote($shop, $postcode);
        } catch (PostcodeLookupFailed) {
            throw new PosException('We cannot check delivery addresses right now. Try again shortly, or choose collection.', 'delivery', 503);
        }
        if ($quote === null) {
            throw new PosException("{$shop->name} no longer delivers to {$postcode}.", 'delivery');
        }
        // A fee that changed since they chose the shop shows up when they reload.
        $this->visit->choose($shop, 'delivery', $quote['postcode'], ['fee' => $quote['fee'], 'min_order' => $quote['min_order']]);

        return $quote;
    }

    /** These pages hold personal details, and their address is the only key to them. */
    private function private(Response $response): Response
    {
        return $response->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'same-origin', 'X-Robots-Tag' => 'noindex']);
    }

    private function storePage(): StorePage
    {
        return new StorePage($this->context->tenant(), Storefront::current(), $this->visit, app(ShopFinder::class), app(OnlineMenu::class));
    }

    private function isOpen(): bool
    {
        return $this->context->tenant()->hasOnlineOrdering() && Storefront::where('is_live', true)->whereNotNull('published_at')->exists();
    }
}
