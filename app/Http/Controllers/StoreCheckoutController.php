<?php

namespace App\Http\Controllers;

use App\Couriers\UberDirect;
use App\Enums\OnlineOrderState;
use App\Exceptions\PosException;
use App\Exceptions\PostcodeLookupFailed;
use App\Http\Controllers\Concerns\ServesStorefront;
use App\Models\Integration;
use App\Models\OnlineOrder;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\Shop;
use App\Payments\GatewayFactory;
use App\Payments\PaymentFailed;
use App\Payments\SimulatedGateway;
use App\Payments\StripeGateway;
use App\Services\DeliveryQuoter;
use App\Services\DeliveryService;
use App\Services\LoyaltyService;
use App\Services\OnlineOrderService;
use App\Support\CurrentCustomer;
use App\Support\Decimal;
use App\Support\Postcode;
use App\Support\StoreVisit;
use App\Support\TrackedOrder;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** Checkout, card payment and the page where a customer follows their order. */
class StoreCheckoutController extends Controller
{
    use ServesStorefront;

    public function __construct(private StoreVisit $visit, private OnlineOrderService $orders, private GatewayFactory $gateways, private CurrentCustomer $current, private LoyaltyService $loyalty) {}

    public function page(): Response|RedirectResponse
    {
        abort_unless($this->isOpen(), 404);
        $page = $this->storePage();
        if (! $page->shop) {
            return redirect()->route('store.menu');
        }
        $gateway = $this->gateways->current();
        $customer = $this->current->get();
        $rules = $this->loyalty->rules();

        return $this->private(response()->view('store.checkout', ['s' => $page, 'customer' => $customer, 'checkout' => [
            'gateway' => $gateway?->name(), 'public_key' => $gateway?->publicKey(),
            'in_person' => ['delivery' => $page->shop->pay_on_delivery, 'collection' => $page->shop->pay_on_collection],
            'url' => route('store.checkout.place'), 'delivery_url' => route('store.checkout.delivery'), 'shop_id' => $page->shop->id, 'postcode' => $this->visit->postcode(),
            'promo_url' => PromoCode::where('is_active', true)->exists() ? route('store.checkout.promo') : null, 'keep' => OnlineOrderService::KEEP_PENCE,
            'points' => $rules ? ['balance' => $customer ? $this->loyalty->balance($customer) : 0, 'step' => $rules->points, 'pence' => $rules->pence, 'per_pound' => $rules->perPound] : null,
            'customer' => $customer ? ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone, 'email' => $customer->email] : null,
            'addresses' => $customer ? $customer->addresses()->latest('updated_at')->limit(5)->get(['id', 'address_line1', 'address_line2', 'town', 'postcode', 'delivery_notes']) : [],
        ]]));
    }

    /** Whether a promo code works, so the checkout can show the new total. place() checks it again. */
    public function promo(Request $request): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $promo = PromoCode::firstWhere('code', PromoCode::normalise($request->validate(['code' => 'required|string|max:40'])['code']));
        $problem = $promo ? $promo->problem(customer: $this->current->get()) : 'That promo code does not exist.';
        if ($problem) {
            throw ValidationException::withMessages(['promo' => $problem]);
        }

        return response()->json(['code' => $promo->code, 'type' => $promo->type, 'value' => Decimal::toPence($promo->value), 'min_spend' => Decimal::toPence($promo->min_spend), 'text' => $promo->describe()]);
    }

    /** Whether the chosen shop delivers to a postcode, and for how much. place() checks it again. */
    public function delivery(Request $request, DeliveryQuoter $quoter): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $data = $request->validate(['shop_id' => 'required|integer', 'postcode' => 'required|string|max:12'], ['postcode.required' => 'Enter your postcode.']);
        $shop = $this->chosen($data['shop_id']);
        if (! Postcode::normalise($data['postcode'])) {
            throw ValidationException::withMessages(['postcode' => 'Enter a full UK postcode, such as NW1 8AB.']);
        }
        $quote = $this->quote($shop, $data['postcode'], $quoter);

        return response()->json(['postcode' => $quote['postcode'], 'fee' => $quote['fee'], 'min_order' => $quote['min_order']]);
    }

    public function place(Request $request, DeliveryQuoter $quoter): JsonResponse
    {
        abort_unless($this->isOpen(), 404);
        $delivery = $request->input('service') === 'delivery';
        $data = $request->validate([
            'uuid' => 'required|uuid', 'shop_id' => 'required|integer', 'service' => 'required|in:collection,delivery',
            'payment' => 'required|in:card,in_person', 'total' => 'required|integer|min:0', 'tip' => 'nullable|integer|min:0|max:5000',
            'promo' => 'nullable|string|max:40', 'points' => 'nullable|integer|min:0|max:1000000',
            'name' => 'required|string|max:100', 'phone' => ['required', 'regex:/^\+?[0-9 ()-]{10,20}$/'], 'email' => 'required|email|max:255', 'notes' => 'nullable|string|max:300',
            'items' => 'required|array|min:1|max:50',
            'items.*.item_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:99', 'items.*.notes' => 'nullable|string|max:255',
            'items.*.modifiers' => 'array|max:50', 'items.*.modifiers.*' => 'integer',
            'items.*.choices' => 'array|max:20', 'items.*.choices.*.slot_id' => 'required|integer', 'items.*.choices.*.item_id' => 'required|integer',
            'items.*.choices.*.modifiers' => 'array|max:50', 'items.*.choices.*.modifiers.*' => 'integer',
        ] + ($delivery ? [
            'address_line1' => 'required|string|max:255', 'address_line2' => 'nullable|string|max:255', 'town' => 'required|string|max:100', 'postcode' => 'required|string|max:12', 'delivery_notes' => 'nullable|string|max:255',
        ] : []), ['phone.regex' => 'Enter a phone number we can call, such as 07700 900123.'], ['address_line1' => 'address', 'name' => 'name']);

        $shop = $this->chosen($data['shop_id']);
        $customer = $this->current->get();
        if (! $customer && ($data['points'] ?? 0) > 0) {
            throw new PosException('You have been logged out. Reload the page and log in to use your points.', 'menu_changed', 409);
        }
        $online = $this->orders->create($shop, $data, $delivery ? $this->quote($shop, $data['postcode'], $quoter) : null, $customer, $this->visit->lastToken());
        $this->visit->remember($online);
        if ($customer && $delivery) {
            $customer->addresses()->updateOrCreate(['address_line1' => $online->address_line1, 'postcode' => $online->postcode],
                ['address_line2' => $online->address_line2, 'town' => $online->town, 'delivery_notes' => $online->delivery_notes])->touch();
        }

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

    /** Only from an order that was handed over. The brand decides whether it is shown. */
    public function review(Request $request, string $token): RedirectResponse
    {
        $online = $this->find($token);
        abort_unless((new TrackedOrder($online))->canBeReviewed(), 403);
        $data = $request->validate(['rating' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:500'], ['rating.required' => 'Choose how many stars.']);
        Review::firstOrCreate(['online_order_id' => $online->id], $data + [
            'shop_id' => $online->shop_id, 'name' => Review::shortName($online->customer_name),
        ]);

        return redirect()->route('store.order', ['token' => $token]);
    }

    /** The page reloads itself when the key changes. */
    public function status(string $token): JsonResponse
    {
        return response()->json(['key' => (new TrackedOrder($this->checked($this->find($token))))->key()])->header('Cache-Control', 'no-store');
    }

    /** Development and the demo brand only: plays the part of the customer's bank. */
    public function simulatePayment(SimulatedGateway $gateway, TenantContext $context, string $token): JsonResponse
    {
        abort_unless($context->tenant()->usesTestServices(), 404);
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
        return OnlineOrder::with(['shop', 'order', 'driver', 'review'])->where('token', $token)->firstOrFail();
    }

    private function checked(OnlineOrder $online): OnlineOrder
    {
        try {
            return $this->orders->confirmPayment($online)->load(['shop', 'order', 'driver', 'review']);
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

    private function chosen(int $shopId): Shop
    {
        $shop = $this->visit->shop();
        if ($shop?->id !== $shopId) {
            // Changed in another tab: the basket on this page belongs to another shop.
            throw new PosException('You changed your shop in another tab. Reload this page to continue.', 'shop_changed', 409);
        }

        return $shop;
    }

    /** @return array{fee: int, min_order: int, postcode: string, lat: ?float, lng: ?float} */
    private function quote(Shop $shop, string $postcode, DeliveryQuoter $quoter): array
    {
        try {
            $quote = $quoter->quote($shop, $postcode);
        } catch (PostcodeLookupFailed) {
            throw new PosException('We cannot check delivery addresses right now. Try again shortly, or choose pickup.', 'delivery', 503);
        }
        if ($quote === null) {
            throw new PosException("{$shop->name} does not deliver to ".(Postcode::normalise($postcode) ?? $postcode).'.', 'delivery');
        }

        return $quote;
    }
}
