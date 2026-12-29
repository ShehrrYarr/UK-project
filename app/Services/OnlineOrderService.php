<?php

namespace App\Services;

use App\Enums\OnlineOrderState;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\User;
use App\Payments\GatewayFactory;
use App\Payments\PaymentFailed;
use App\Payments\PaymentGateway;
use App\Support\Decimal;
use App\Support\ShopPulse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An online order from checkout to the kitchen.
 *
 * Card companies are only called outside database transactions, and settle() can be repeated,
 * so a crash or a slow answer never loses money or leaves the shop's stock locked.
 */
class OnlineOrderService
{
    /** A checkout that is not paid by then is dropped. */
    private const PAY_WITHIN_MINUTES = 30;

    /** Discounts never take an order below this. */
    public const KEEP_PENCE = 100;

    public function __construct(
        private OnlineMenu $menus,
        private OrderPricer $pricer,
        private OrderService $orders,
        private GatewayFactory $gateways,
        private CustomerMessages $messages,
        private LoyaltyService $loyalty,
    ) {}

    /**
     * What a basket costs right now.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{fee: int, min_order: int}|null  $quote  for deliveries
     * @param  array{name: string, pence: int}|null  $off  from discount()
     * @return array<string, mixed> OrderPricer's result
     */
    public function price(Shop $shop, array $items, ?array $quote, ?array $off = null): array
    {
        $catalog = $this->menus->current($shop)['data'];
        $this->checkForSale($items, $catalog, $this->menus->soldOut($shop, $catalog));
        if ($quote && $quote['fee'] > 0) {
            $catalog['fees'][] = ['id' => null, 'name' => 'Delivery', 'type' => 'fixed', 'value' => $quote['fee'], 'applies_to' => 'takeaway', 'automatic' => true, 'rate' => $catalog['default_rate']];
        }

        if ($off) {
            $catalog['discounts'] = [['id' => 'online', 'name' => $off['name'], 'type' => 'fixed', 'value' => $off['pence']]];
        }

        $priced = $this->pricer->price($catalog, ['order_type' => 'takeaway', 'fee_ids' => [], 'items' => $items, 'discount_id' => $off ? 'online' : null]);
        if ($quote && $priced['subtotal'] < $quote['min_order']) {
            throw new PosException('The minimum for delivery to you is '.Decimal::gbp(Decimal::fromPence($quote['min_order'])).'.', 'below_minimum');
        }

        return $priced;
    }

    /** @throws PosException when a dish is no longer sold or has run out */
    private function checkForSale(array $items, array $catalog, array $soldOut): void
    {
        $menu = array_column($catalog['items'], null, 'id');
        foreach ($items as $row) {
            if (($menu[$row['item_id']]['hidden'] ?? true)) {
                throw new PosException('Something in your basket is no longer on the menu.', 'menu_changed', 409);
            }
            foreach ([$row['item_id'], ...array_column($row['choices'] ?? [], 'item_id')] as $id) {
                if (isset($soldOut[$id])) {
                    throw new PosException("Sorry, {$menu[$id]['name']} has just sold out.", 'menu_changed', 409);
                }
            }
        }
    }

    /**
     * The part of an old basket that can still be ordered.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function stillForSale(Shop $shop, array $items): array
    {
        $catalog = $this->menus->current($shop)['data'];
        $soldOut = $this->menus->soldOut($shop, $catalog);

        return array_values(array_filter($items, function (array $row) use ($catalog, $soldOut) {
            try {
                $this->checkForSale([$row], $catalog, $soldOut);
                $this->pricer->price($catalog, ['order_type' => 'takeaway', 'items' => [$row]]); // its extras and choices too

                return true;
            } catch (PosException) {
                return false;
            }
        }));
    }

    /**
     * What a whole checkout costs, with the promo code and points in it.
     *
     * @param  array<string, mixed>  $data  items, and when known: promo, points, email, phone
     * @param  bool  $lock  inside the transaction that stores the order, so the last use of a code cannot be taken twice
     * @return array{array<string, mixed>, ?PromoCode, int} the prices, the promo code and the points
     */
    public function priceCheckout(Shop $shop, array $data, ?array $quote, ?Customer $customer, bool $lock = false): array
    {
        $promo = null;
        if ($data['promo'] ?? null) {
            $promo = PromoCode::when($lock, fn ($query) => $query->lockForUpdate())->firstWhere('code', PromoCode::normalise($data['promo']));
        }
        $points = $customer ? (int) ($data['points'] ?? 0) : 0;
        $priced = $this->price($shop, $data['items'], $quote);
        if (($data['promo'] ?? null) || $points > 0) {
            $problem = ($data['promo'] ?? null) ? ($promo ? $promo->problem($priced['subtotal'], $customer, $data['email'] ?? null, $data['phone'] ?? null) : 'That promo code does not exist.') : null;
            if ($problem) {
                throw new PosException($problem, 'promo');
            }
            $priced = $this->price($shop, $data['items'], $quote, $this->discount($priced['subtotal'], $promo, $points));
        }

        return [$priced, $promo, $points];
    }

    /** The most points someone can use on this order: whole steps, and at least £1 stays to be paid. */
    public function usablePoints(int $subtotal, ?PromoCode $promo, int $balance): int
    {
        $rules = $this->loyalty->rules();
        if (! $rules || $rules->pence < 1) {
            return 0;
        }
        $limit = max(0, $subtotal - self::KEEP_PENCE);

        return min(intdiv($balance, $rules->points), intdiv($limit - ($promo ? min($limit, $promo->amount($subtotal)) : 0), $rules->pence)) * $rules->points;
    }

    /**
     * Stores a checkout. Repeating the same request returns the same order.
     *
     * @param  array<string, mixed>  $data  validated with StoreCheckout::rules()
     * @param  ?string  $replaces  this visitor's previous checkout, which is dropped if it was never paid
     */
    public function create(Shop $shop, array $data, ?array $quote, ?Customer $customer = null, ?string $replaces = null): OnlineOrder
    {
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        if ($existing = $this->repeated($shop, $data['uuid'], $hash)) {
            return $existing;
        }
        if (! $shop->isTaking($data['service'])) {
            throw new PosException("{$shop->name} is not taking ".Shop::serviceName($data['service']).' orders at the moment.', 'closed', 409);
        }
        $isCard = $data['payment'] === 'card';
        $gateway = $isCard ? $this->gateways->current() : null;
        if ($isCard ? $gateway === null : ! ($data['service'] === 'delivery' ? $shop->pay_on_delivery : $shop->pay_on_collection)) {
            throw new PosException('This shop does not take that kind of payment. Choose another one.', 'payment_method');
        }

        // Otherwise the abandoned checkout would still hold their points or promo code.
        if ($replaces && $unpaid = OnlineOrder::where('token', $replaces)->where('state', OnlineOrderState::AwaitingPayment)->first()) {
            $this->close($unpaid, OnlineOrderState::Expired, 'You changed your order.');
        }

        try {
            $online = DB::transaction(fn () => $this->store($shop, $data, $quote, $customer, $isCard, $gateway, $hash), attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            return $this->repeated($shop, $data['uuid'], $hash) ?? throw $e;
        }

        if (! $gateway) {
            return $this->place($online, 'none');
        }

        try {
            $payment = $gateway->start($online->setRelation('shop', $shop));
        } catch (PaymentFailed $e) {
            report($e);
            $this->loyalty->giveBack($online);
            $online->delete();
            throw new PosException('Card payments are not working right now. Please try again, or choose another way to pay.', 'payment_failed', 502);
        }
        $online->update(['payment_ref' => $payment['ref'], 'payment_state' => 'pending']);

        return $online;
    }

    /** Prices a checkout and stores it, together with the promo code and points it uses. */
    private function store(Shop $shop, array $data, ?array $quote, ?Customer $customer, bool $isCard, ?PaymentGateway $gateway, string $hash): OnlineOrder
    {
        [$priced, $promo, $points] = $this->priceCheckout($shop, $data, $quote, $customer, lock: true);
        if ($priced['total'] !== $data['total']) {
            throw new PosException('Prices have changed. Please check your basket.', 'menu_changed', 409);
        }
        if ($isCard && $priced['total'] < 30) {
            throw new PosException('Card payments start at £0.30.', 'payment_method');
        }

        $online = OnlineOrder::create([
            'shop_id' => $shop->id, 'token' => Str::random(40), 'client_uuid' => $data['uuid'], 'request_hash' => $hash,
            'customer_id' => $customer?->id, 'promo_code_id' => $promo?->id, 'points_spent' => $points, 'points_rate' => $customer ? $this->loyalty->rules()?->perPound : null,
            'state' => OnlineOrderState::AwaitingPayment, 'service' => $data['service'],
            'customer_name' => $data['name'], 'customer_phone' => $data['phone'], 'customer_email' => $data['email'], 'notes' => $data['notes'] ?? null,
            'cart' => $data['items'], 'priced' => $priced, 'subtotal' => Decimal::fromPence($priced['subtotal']), 'discount_amount' => Decimal::fromPence($priced['discount']),
            'delivery_fee' => Decimal::fromPence($quote['fee'] ?? 0), 'total_amount' => Decimal::fromPence($priced['total']),
            'tip_amount' => Decimal::fromPence($isCard && $quote ? ($data['tip'] ?? 0) : 0),
            'payment_method' => $isCard ? 'card' : 'in_person', 'payment_gateway' => $gateway?->name(),
            'minutes' => $shop->prep_minutes + ($quote ? $shop->delivery_minutes : 0),
        ] + ($quote ? [
            'address_line1' => $data['address_line1'], 'address_line2' => $data['address_line2'] ?? null, 'town' => $data['town'], 'postcode' => $quote['postcode'],
            'latitude' => $quote['lat'], 'longitude' => $quote['lng'], 'delivery_notes' => $data['delivery_notes'] ?? null,
        ] : []));
        if ($points > 0) {
            $this->loyalty->spend($customer, $online, $points);
        }

        return $online;
    }

    /**
     * Promo code and points together. At least £1 always stays to be paid. checkout.js does the same sum.
     *
     * @return array{name: string, pence: int}
     */
    private function discount(int $subtotal, ?PromoCode $promo, int $points): array
    {
        $limit = max(0, $subtotal - self::KEEP_PENCE);
        $off = $promo ? min($limit, $promo->amount($subtotal)) : 0;
        $rules = $points > 0 ? $this->loyalty->rules() : null;
        if ($points > 0) {
            if (! $rules || $points % $rules->points !== 0 || $rules->worth($points) > $limit - $off) {
                throw new PosException('Your points cannot be used like this any more. Check your basket to see what changed.', 'menu_changed', 409);
            }
            $off += $rules->worth($points);
        }

        return ['name' => implode(' and ', array_filter([$promo?->code, $points > 0 ? "{$points} points" : null])), 'pence' => $off];
    }

    /** Asks the card company whether the customer has paid, and if so hands the order to the shop. */
    public function confirmPayment(OnlineOrder $online): OnlineOrder
    {
        if ($online->state !== OnlineOrderState::AwaitingPayment || $online->payment_ref === null) {
            return $online;
        }
        $payment = $this->gateways->named($online->payment_gateway)->find($online->payment_ref);
        if ($payment['state'] !== 'authorised' || $payment['amount'] !== $online->chargePence()) {
            return $online;
        }
        if ($online->created_at->lt(now()->subMinutes(self::PAY_WITHIN_MINUTES))) {
            return $this->close($online, OnlineOrderState::Expired, 'The payment took too long.');
        }

        return $this->place($online, 'authorised');
    }

    /**
     * Creates the real order, which deducts stock and shows it in the kitchen, then takes the card money.
     *
     * @param  ?User  $user  null when the shop accepts automatically
     */
    public function accept(OnlineOrder $online, ?User $user, ?int $minutes = null): OnlineOrder
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $online = DB::transaction(function () use ($online, $user, $minutes) {
                    $online = $this->lockPlaced($online);
                    $now = now()->toImmutable();
                    $today = $now->setTimezone(tenant_timezone())->toDateString();
                    $last = Order::where('shop_id', $online->shop_id)->where('business_date', $today)->where('order_no', 'like', 'W-%')->pluck('order_no')
                        ->map(fn (string $number) => (int) substr($number, 2))->max();

                    $order = $this->orders->record([
                        'shop_id' => $online->shop_id, 'client_uuid' => $online->client_uuid, 'order_no' => sprintf('W-%04d', $last + 1), 'business_date' => $today,
                        'order_source' => $online->isDelivery() ? OrderSource::Delivery : OrderSource::Online, 'order_type' => 'takeaway',
                        'status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid, 'prices_include_vat' => true,
                        'kitchen_notes' => $online->notes, 'created_by' => $user?->id, 'placed_at' => $now,
                    ], $online->priced);
                    $this->orders->deductStock($order, $user);

                    $online->update(['state' => OnlineOrderState::Accepted, 'accepted_at' => $now, 'seen_at' => $user ? $now : null, 'due_at' => $now->addMinutes($minutes ?? $online->minutes), 'order_id' => $order->id]);

                    return $online;
                }, attempts: 3);

                return $this->settle($online);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            } catch (InsufficientStockException $e) {
                throw new PosException($e->getMessage(), 'out_of_stock');
            }
        }
    }

    public function reject(OnlineOrder $online, string $reason): OnlineOrder
    {
        DB::transaction(fn () => $this->lockPlaced($online));

        return $this->close($online, OnlineOrderState::Rejected, $reason);
    }

    /**
     * Brings the card payment in line with the order: takes the money for an accepted order, releases it for
     * a closed one. Does nothing when there is nothing to do, and a failure is tried again later.
     */
    public function settle(OnlineOrder $online): OnlineOrder
    {
        $online->refresh();
        if ($online->payment_method !== 'card' || ! in_array($online->payment_state, ['pending', 'authorised'], true) || $online->payment_ref === null) {
            return $online;
        }

        try {
            if ($online->isCancelled()) {
                $gateway = $this->gateways->named($online->payment_gateway);
                // The money can have been taken in the same moment the order was cancelled.
                if ($gateway->find($online->payment_ref)['state'] === 'captured') {
                    $gateway->refund($online->payment_ref, $online->chargePence(), "undo-{$online->token}");
                } else {
                    $gateway->release($online->payment_ref);
                }
                $online->update(['payment_state' => 'released', 'payment_error' => null]);
            } elseif ($online->state === OnlineOrderState::Accepted) {
                $this->gateways->named($online->payment_gateway)->capture($online->payment_ref);
                $this->markPaid($online);
            }
        } catch (PaymentFailed $e) {
            report($e);
            $online->update(['payment_error' => mb_substr($e->getMessage(), 0, 255)]);
        }

        return $online;
    }

    /**
     * Closes orders nobody accepted in time or paid for, and retries card payments that failed to settle.
     * The scheduler runs this every minute; the order pages also run it for their own shop.
     */
    public function tend(?int $shopId = null): void
    {
        $orders = fn () => OnlineOrder::when($shopId, fn ($query) => $query->where('shop_id', $shopId))->limit(50);

        foreach ($orders()->where('state', OnlineOrderState::Placed)->where('accept_by', '<', now())->get() as $online) {
            $this->close($online, OnlineOrderState::Expired, 'The shop did not answer in time.');
        }
        foreach ($orders()->where('state', OnlineOrderState::AwaitingPayment)->where('created_at', '<', now()->subMinutes(self::PAY_WITHIN_MINUTES))->get() as $online) {
            $this->close($online, OnlineOrderState::Expired, 'The payment was not finished.');
        }
        if ($shopId === null) {
            // Customers who paid but closed the page before it could tell us.
            foreach ($orders()->where('state', OnlineOrderState::AwaitingPayment)->where('payment_state', 'pending')->where('updated_at', '<', now()->subMinute())->get() as $online) {
                $online->touch();
                try {
                    $this->confirmPayment($online);
                } catch (PaymentFailed $e) {
                    report($e);
                }
            }
        }
        $unsettled = $orders()->where('payment_method', 'card')->whereIn('payment_state', ['pending', 'authorised'])
            ->whereNotIn('state', [OnlineOrderState::AwaitingPayment, OnlineOrderState::Placed])->where('updated_at', '<', now()->subMinute());
        foreach ($unsettled->get() as $online) {
            $online->touch();
            $this->settle($online);
        }
    }

    private function place(OnlineOrder $online, string $paymentState): OnlineOrder
    {
        $placed = DB::transaction(function () use ($online, $paymentState) {
            $online = OnlineOrder::with('shop')->lockForUpdate()->findOrFail($online->id);
            if ($online->state !== OnlineOrderState::AwaitingPayment) {
                return null; // the webhook and the customer's own page can both get here
            }
            $online->update(['state' => OnlineOrderState::Placed, 'payment_state' => $paymentState, 'placed_at' => now(), 'accept_by' => now()->addMinutes($online->shop->accept_minutes)]);

            return $online;
        });
        if ($placed?->shop->auto_accept) {
            try {
                return $this->accept($placed, null);
            } catch (PosException) {
                // Out of stock: a person has to decide.
            }
        }

        return $online->refresh();
    }

    private function close(OnlineOrder $online, OnlineOrderState $state, string $reason): OnlineOrder
    {
        $closed = OnlineOrder::whereKey($online->id)->whereIn('state', [OnlineOrderState::AwaitingPayment, OnlineOrderState::Placed])
            ->update(['state' => $state, 'closed_at' => now(), 'close_reason' => $reason]);

        if ($closed) {
            // The update above skips model events.
            ShopPulse::changed($online->shop_id);
            $this->messages->later($online->id);
            $this->loyalty->giveBack($online);
        }

        return $closed ? $this->settle($online) : $online->refresh();
    }

    private function lockPlaced(OnlineOrder $online): OnlineOrder
    {
        $online = OnlineOrder::lockForUpdate()->findOrFail($online->id);
        if ($online->state !== OnlineOrderState::Placed) {
            throw new PosException('Someone has already dealt with this order, or it ran out of time.', 'not_waiting', 409);
        }

        return $online;
    }

    private function markPaid(OnlineOrder $online): void
    {
        DB::transaction(function () use ($online) {
            $locked = OnlineOrder::lockForUpdate()->findOrFail($online->id);
            if ($locked->payment_state === 'captured') {
                return;
            }
            $order = Order::lockForUpdate()->findOrFail($locked->order_id);
            if ($order->status === OrderStatus::Cancelled) {
                return; // settle() gives the money back next time
            }
            // The tip is the driver's, so it is not part of the sale.
            Payment::create(['shop_id' => $order->shop_id, 'order_id' => $order->id, 'method' => PaymentMethod::Online, 'amount' => $order->total_amount, 'created_by' => null, 'paid_at' => now()]);
            $order->update(['payment_status' => PaymentStatus::Paid]);
            $locked->update(['payment_state' => 'captured', 'payment_error' => null]);
        });
        $online->refresh();
    }

    private function repeated(Shop $shop, string $uuid, string $hash): ?OnlineOrder
    {
        $online = OnlineOrder::where('shop_id', $shop->id)->where('client_uuid', $uuid)->first();
        if ($online && ! hash_equals($online->request_hash, $hash)) {
            throw new PosException('This order was already sent. Start a new one.', 'already_sent', 409);
        }

        return $online;
    }
}
