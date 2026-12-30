<?php

namespace App\Services;

use App\Enums\OnlineOrderState;
use App\Exceptions\PosException;
use App\Exceptions\PostcodeLookupFailed;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\PromoCode;
use App\Models\Review;
use App\Models\Shop;
use App\Payments\GatewayFactory;
use App\Payments\PaymentFailed;
use App\Payments\SimulatedGateway;
use App\Payments\StripeGateway;
use App\Support\Decimal;
use App\Support\Postcode;
use App\Support\TrackedOrder;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/** What a customer does between the basket and the review. The website and the customer app both use it, so their rules cannot differ. */
class StoreCheckout
{
    public function __construct(
        private TenantContext $context,
        private OnlineOrderService $orders,
        private GatewayFactory $gateways,
        private LoyaltyService $loyalty,
        private DeliveryQuoter $quoter,
        private CheckoutRewards $rewards,
    ) {}

    /** @return array<string, mixed> validation rules for the dishes in a basket */
    public static function basketRules(): array
    {
        return [
            'items' => 'required|array|min:1|max:50',
            'items.*.item_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:99', 'items.*.notes' => 'nullable|string|max:255',
            'items.*.modifiers' => 'array|max:50', 'items.*.modifiers.*' => 'integer',
            'items.*.choices' => 'array|max:20', 'items.*.choices.*.slot_id' => 'required|integer', 'items.*.choices.*.item_id' => 'required|integer',
            'items.*.choices.*.modifiers' => 'array|max:50', 'items.*.choices.*.modifiers.*' => 'integer',
        ];
    }

    /** @return array<string, mixed> validation rules for a complete order */
    public static function rules(bool $delivery): array
    {
        return [
            'uuid' => 'required|uuid', 'service' => 'required|in:collection,delivery',
            'payment' => 'required|in:card,in_person', 'total' => 'required|integer|min:0', 'tip' => 'nullable|integer|min:0|max:5000',
            'promo' => 'nullable|string|max:40', 'points' => 'nullable|integer|min:0|max:1000000',
            'name' => 'required|string|max:100', 'phone' => ['required', CustomerAccounts::PHONE], 'email' => 'required|email|max:255', 'notes' => 'nullable|string|max:300',
        ] + self::basketRules() + ($delivery ? [
            'address_line1' => 'required|string|max:255', 'address_line2' => 'nullable|string|max:255', 'town' => 'required|string|max:100', 'postcode' => 'required|string|max:12', 'delivery_notes' => 'nullable|string|max:255',
        ] : []);
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['phone.regex' => CustomerAccounts::PHONE_HINT];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return ['address_line1' => 'address'];
    }

    /** @return array<string, mixed> how this shop can be paid */
    public function payments(Shop $shop): array
    {
        $gateway = $this->gateways->forShop($shop);

        return [
            'gateway' => $gateway?->name(), 'public_key' => $gateway?->publicKey(),
            'test_mode' => $gateway !== null && ($gateway->name() === 'simulated' || StripeGateway::isTestKey($gateway->publicKey())),
            'in_person' => ['delivery' => $shop->pay_on_delivery, 'collection' => $shop->pay_on_collection],
        ];
    }

    /** @return array{balance: int, step: int, pence: int, per_pound: int}|null null when the brand has no points */
    public function points(?Customer $customer): ?array
    {
        $rules = $this->loyalty->rules();

        return $rules ? ['balance' => $customer ? $this->loyalty->balance($customer) : 0, 'step' => $rules->points, 'pence' => $rules->pence, 'per_pound' => $rules->perPound] : null;
    }

    /**
     * Whether a promo code works, so the checkout can show the new total. place() checks it again.
     *
     * @return array<string, mixed>
     */
    public function promo(string $code, ?Customer $customer): array
    {
        $promo = PromoCode::firstWhere('code', PromoCode::normalise($code));
        $problem = $promo ? $promo->problem(customer: $customer) : 'That promo code does not exist.';
        if ($problem) {
            throw ValidationException::withMessages(['promo' => $problem]);
        }

        return ['code' => $promo->code, 'type' => $promo->type, 'value' => Decimal::toPence($promo->value), 'min_spend' => Decimal::toPence($promo->min_spend), 'text' => $promo->describe()];
    }

    /**
     * Whether a shop delivers to a postcode, and for how much. place() checks it again.
     *
     * @return array{postcode: string, fee: int, min_order: int}
     */
    public function delivery(Shop $shop, string $postcode): array
    {
        if (! Postcode::normalise($postcode)) {
            throw ValidationException::withMessages(['postcode' => 'Enter a full UK postcode, such as NW1 8AB.']);
        }
        $quote = $this->quote($shop, $postcode);

        return ['postcode' => $quote['postcode'], 'fee' => $quote['fee'], 'min_order' => $quote['min_order']];
    }

    /**
     * What a basket costs, for the app: it shows these numbers instead of calculating its own.
     *
     * @param  array<string, mixed>  $data  items, and when known: service, postcode, promo, points
     * @return array<string, mixed> money in pence
     */
    public function price(Shop $shop, array $data, ?Customer $customer): array
    {
        $quote = ($data['service'] ?? null) === 'delivery' && ($data['postcode'] ?? null) ? $this->delivery($shop, $data['postcode']) : null;
        $points = $this->points($customer);
        if (($data['points'] ?? 0) > ($points['balance'] ?? 0)) {
            throw new PosException('You no longer have that many points.', 'menu_changed', 409);
        }
        [$priced, $promo] = $this->orders->priceCheckout($shop, $data, $quote, $customer);

        return [
            'lines' => array_map(fn (array $line) => ['item_id' => $line['item_id'], 'name' => $line['name'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'amount' => $line['amount'],
                'allergens' => TrackedOrder::allergens($line)], $priced['lines']),
            'subtotal' => $priced['subtotal'], 'discount' => $priced['discount'], 'discount_name' => $priced['discount_name'],
            'fees' => array_map(fn (array $fee) => ['name' => $fee['name'], 'amount' => $fee['gross']], $priced['fees']),
            'total' => $priced['total'], 'vat' => $priced['vat'], 'delivery' => $quote,
            'promo' => $promo ? ['code' => $promo->code, 'text' => $promo->describe()] : null,
            'points' => $points ? $points + [
                'usable' => $this->rewards->usablePoints($priced['subtotal'], $promo, $points['balance']),
                'earns' => $customer ? intdiv($priced['total'] - ($quote['fee'] ?? 0), 100) * $points['per_pound'] : 0,
            ] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     * @param  ?string  $replaces  this visitor's previous checkout, which is dropped if it was never paid
     */
    public function place(Shop $shop, array $data, ?Customer $customer, ?string $replaces, string $with = OnlineOrder::WITH_WEBSITE): OnlineOrder
    {
        $delivery = $data['service'] === 'delivery';
        $online = $this->orders->create($shop, $data, $delivery ? $this->quote($shop, $data['postcode']) : null, $customer, $replaces, $with);
        if ($customer && $delivery) {
            $customer->addresses()->updateOrCreate(['address_line1' => $online->address_line1, 'postcode' => $online->postcode],
                ['address_line2' => $online->address_line2, 'town' => $online->town, 'delivery_notes' => $online->delivery_notes])->touch();
        }

        return $online;
    }

    /**
     * What the customer's device needs to finish a card payment, or null when there is nothing left to pay now.
     *
     * @return array{gateway: string, public_key: string, secret: string}|null
     */
    public function toPay(OnlineOrder $online): ?array
    {
        if ($online->state !== OnlineOrderState::AwaitingPayment) {
            return null;
        }
        try {
            $gateway = $this->gateways->forOrder($online);

            return ['gateway' => $gateway->name(), 'public_key' => $gateway->publicKey(), 'secret' => $gateway->find($online->payment_ref ?? '')['secret']];
        } catch (PaymentFailed $e) {
            report($e);
            throw new PosException('Card payments are not working right now. Please try again in a moment.', 'payment_failed', 502);
        }
    }

    /** The random token is the only key to an order, for guests as well. Null when this brand has no such order. */
    public function find(string $token): ?OnlineOrder
    {
        return OnlineOrder::with(['shop', 'order', 'driver', 'review'])->where('token', $token)->first();
    }

    /** Asks the card company first when the payment is still open. */
    public function checked(OnlineOrder $online): OnlineOrder
    {
        try {
            return $this->orders->confirmPayment($online)->load(['shop', 'order', 'driver', 'review']);
        } catch (PaymentFailed $e) {
            report($e);

            return $online;
        }
    }

    /** Development and the demo brand only: plays the part of the customer's bank. */
    public function simulatePayment(OnlineOrder $online, SimulatedGateway $gateway): void
    {
        abort_unless($this->context->tenant()->usesTestServices() && $online->payment_gateway === 'simulated' && $online->payment_ref !== null, 404);
        if ($online->payment_state === 'pending') {
            $gateway->authorise($online->payment_ref);
        }
        $this->orders->confirmPayment($online);
    }

    /** @return array<string, string> */
    public static function reviewRules(): array
    {
        return ['rating' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:500'];
    }

    /**
     * Only from an order that was handed over. The brand decides whether it is shown.
     *
     * @param  array<string, mixed>  $data  validated with reviewRules()
     */
    public function review(OnlineOrder $online, array $data): Review
    {
        abort_unless((new TrackedOrder($online))->canBeReviewed(), 403, 'This order cannot be reviewed.');

        return Review::firstOrCreate(['online_order_id' => $online->id], $data + ['shop_id' => $online->shop_id, 'name' => Review::shortName($online->customer_name)]);
    }

    /** @return array{fee: int, min_order: int, postcode: string, lat: ?float, lng: ?float} */
    public function quote(Shop $shop, string $postcode): array
    {
        try {
            $quote = $this->quoter->quote($shop, $postcode);
        } catch (PostcodeLookupFailed) {
            throw new PosException('We cannot check delivery addresses right now. Try again shortly, or choose pickup.', 'delivery', 503);
        }
        if ($quote === null) {
            throw new PosException("{$shop->name} does not deliver to ".(Postcode::normalise($postcode) ?? $postcode).'.', 'delivery');
        }

        return $quote;
    }
}
