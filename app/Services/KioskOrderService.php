<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\Device;
use App\Models\KioskOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\Shift;
use App\Models\Shop;
use App\Payments\Kiosk\CardReaders;
use App\Payments\PaymentFailed;
use App\Support\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * An order from a kiosk, up to the kitchen. One for the counter is stored at once, but waits for the till to take the
 * money (OrderService::pay). One paid by card is stored when the card company says yes.
 *
 * Card companies are only called outside database transactions, and everything here can be repeated.
 */
class KioskOrderService
{
    /** Someone who has not paid at the counter by then is not coming. */
    public const COUNTER_MINUTES = 30;

    /** For tapping a card, with room for a second try. */
    private const CARD_MINUTES = 3;

    public const NOT_PAID = 'Not paid at the counter';

    public function __construct(
        private KioskMenu $menus,
        private OrderPricer $pricer,
        private OrderService $orders,
        private CheckoutRewards $rewards,
        private LoyaltyService $loyalty,
        private CardReaders $readers,
    ) {}

    /** Why this kiosk takes no orders now, or null. */
    public function closed(Device $device): ?string
    {
        return match (true) {
            $device->paused_at !== null => 'paused',
            // Somebody has to be there to take money and answer questions.
            ! Shift::where('shop_id', $device->shop_id)->where('status', 'open')->exists() => 'no_shift',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data  order_type, items, and when known: promo, points
     * @param  bool  $lock  inside the transaction that stores the order
     * @return array{array<string, mixed>, ?PromoCode, int} the prices, the promo code and the points
     */
    public function price(Shop $shop, array $data, ?Customer $customer, bool $lock = false): array
    {
        $catalog = $this->menus->current($shop)['data'];
        $this->menus->checkForSale($shop, $data['items'], $catalog);
        // Codes for new customers also look at what they ordered online without logging in.
        $person = $customer ? ['email' => $customer->email, 'phone' => $customer->phone] : [];
        [$priced, $promo, $points] = $this->rewards->apply($person + $data, $customer, $lock, function (?array $off) use ($catalog, $data) {
            $discounts = $off ? [['id' => 'kiosk', 'name' => $off['name'], 'type' => 'fixed', 'value' => $off['pence']]] : [];

            return $this->pricer->price(['discounts' => $discounts] + $catalog, ['order_type' => $data['order_type'], 'fee_ids' => [], 'items' => $data['items'], 'discount_id' => $off ? 'kiosk' : null]);
        });
        if ($promo && $promo->for_whom !== 'all' && $customer === null) {
            // Nobody knows whether this person has used it before.
            throw new PosException("Scan the code with your phone and sign in to use {$promo->code}.", 'promo');
        }

        return [$priced, $promo, $points];
    }

    /**
     * Stores an order. Repeating the same request returns the same order.
     *
     * @param  array<string, mixed>  $data  uuid, order_type, payment, total, items, promo, points
     */
    public function create(Device $device, array $data, ?Customer $customer): KioskOrder
    {
        $shop = $device->shop;
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        if ($existing = $this->repeated($shop, $data['uuid'], $hash)) {
            return $existing;
        }
        if ($this->closed($device)) {
            throw new PosException('This kiosk is not taking orders at the moment. Please order at the counter.', 'closed', 409);
        }
        $reader = $data['payment'] === 'card' ? $this->readers->current() : null;
        if ($data['payment'] === 'card' && $reader === null) {
            throw new PosException('This kiosk cannot take cards. Please pay at the counter.', 'payment_method');
        }

        $kiosk = $this->retrying(fn () => DB::transaction(function () use ($device, $shop, $data, $customer, $reader, $hash) {
            [$priced, $promo, $points] = $this->price($shop, $data, $customer, lock: true);
            if ($priced['total'] !== $data['total']) {
                throw new PosException('Prices have changed. Please check your order.', 'menu_changed', 409);
            }
            if ($reader && $priced['total'] < 30) {
                throw new PosException('Card payments start at £0.30.', 'payment_method');
            }
            $kiosk = KioskOrder::create([
                'shop_id' => $shop->id, 'device_id' => $device->id, 'client_uuid' => $data['uuid'], 'request_hash' => $hash,
                'customer_id' => $customer?->id, 'promo_code_id' => $promo?->id, 'points_spent' => $points, 'points_rate' => $customer ? $this->loyalty->rules()?->perPound : null,
                'state' => $reader ? KioskOrder::PAYING : KioskOrder::WAITING, 'payment' => $data['payment'], 'gateway' => $reader?->name(),
                'order_type' => $data['order_type'], 'priced' => $priced, 'discount_amount' => Decimal::fromPence($priced['discount']), 'total_amount' => Decimal::fromPence($priced['total']),
                'expires_at' => now()->addMinutes($reader ? self::CARD_MINUTES : self::COUNTER_MINUTES),
            ]);
            if ($points > 0) {
                $this->loyalty->spend($customer, $kiosk, $points);
            }
            if ($reader === null) {
                $kiosk->update(['order_id' => $this->record($kiosk, OrderStatus::Waiting, PaymentStatus::Unpaid)->id]);
            }

            return $kiosk;
        }, attempts: 3), fn () => $this->repeated($shop, $data['uuid'], $hash));

        if ($reader && $kiosk->payment_ref === null) {
            try {
                $kiosk->update(['payment_ref' => $reader->start($kiosk), 'payment_state' => 'pending']);
            } catch (PaymentFailed $e) {
                report($e);
                $this->close($kiosk);
                throw new PosException('The card reader is not working right now. Please pay at the counter.', 'payment_failed', 502);
            }
        }

        return $kiosk;
    }

    /**
     * Asks the card company what became of a payment. An approved one becomes a sale, a refused one is closed so that
     * the customer can choose again.
     */
    public function check(KioskOrder $kiosk): KioskOrder
    {
        if ($kiosk->payment_state !== 'pending' || $kiosk->payment_ref === null) {
            return $kiosk;
        }
        $payment = $this->readers->named($kiosk->gateway)->find($kiosk->payment_ref);
        if ($payment['state'] === 'approved') {
            return $this->approved($kiosk);
        }
        if (in_array($payment['state'], ['declined', 'cancelled'], true)) {
            $kiosk->update(['payment_state' => $payment['state']]);
            $this->close($kiosk);
        }

        return $kiosk->refresh();
    }

    /** The customer goes back to the basket instead of paying. If the card was faster, the order stands. */
    public function cancel(KioskOrder $kiosk): KioskOrder
    {
        if ($kiosk->state === KioskOrder::PAYING && $kiosk->payment_ref !== null) {
            $this->readers->named($kiosk->gateway)->cancel($kiosk->payment_ref);
            $kiosk = $this->check($kiosk);
        }

        return $kiosk;
    }

    /** Closes orders nobody paid for, and finishes card payments the kiosk could not ask about any more. */
    public function tend(?int $shopId = null): void
    {
        $late = KioskOrder::whereIn('state', [KioskOrder::PAYING, KioskOrder::WAITING])->where('expires_at', '<', now())->when($shopId, fn ($query) => $query->where('shop_id', $shopId))->limit(50)->get();
        foreach ($late as $kiosk) {
            if ($kiosk->state === KioskOrder::WAITING) {
                $this->expire($kiosk);
            } elseif ($kiosk->payment_ref === null) {
                $this->close($kiosk); // the server stopped before the reader was asked
            } else {
                try {
                    $this->cancel($kiosk);
                } catch (PaymentFailed $e) {
                    report($e);
                }
            }
        }
    }

    /** The card was charged, so the sale is stored whatever the stock says by now. */
    private function approved(KioskOrder $kiosk): KioskOrder
    {
        return $this->retrying(fn () => DB::transaction(function () use ($kiosk) {
            $kiosk = KioskOrder::lockForUpdate()->findOrFail($kiosk->id);
            if ($kiosk->state !== KioskOrder::PAYING) {
                return $kiosk; // the kiosk and the every-minute check can both get here
            }
            $order = $this->record($kiosk, OrderStatus::Pending, PaymentStatus::Paid);
            Payment::create(['shop_id' => $order->shop_id, 'order_id' => $order->id, 'method' => PaymentMethod::Kiosk, 'amount' => $order->total_amount, 'created_by' => null, 'paid_at' => now()]);
            $this->orders->deductStock($order, null, sold: true);
            $kiosk->update(['order_id' => $order->id, 'state' => KioskOrder::DONE, 'payment_state' => 'approved']);

            return $kiosk;
        }, attempts: 3));
    }

    private function record(KioskOrder $kiosk, OrderStatus $status, PaymentStatus $payment): Order
    {
        $now = now()->toImmutable();
        $today = $now->setTimezone(tenant_timezone())->toDateString();
        $last = Order::where('shop_id', $kiosk->shop_id)->where('business_date', $today)->where('order_no', 'like', 'K-%')->pluck('order_no')->map(fn (string $number) => (int) substr($number, 2))->max();

        return $this->orders->record([
            'shop_id' => $kiosk->shop_id, 'client_uuid' => $kiosk->client_uuid, 'order_no' => sprintf('K-%04d', $last + 1), 'business_date' => $today,
            'order_source' => OrderSource::Kiosk, 'order_type' => $kiosk->order_type, 'status' => $status, 'payment_status' => $payment, 'prices_include_vat' => true, 'placed_at' => $now,
        ], $kiosk->priced);
    }

    private function expire(KioskOrder $kiosk): void
    {
        DB::transaction(function () use ($kiosk) {
            // The order first, in the same turn as the till's payment, so the two cannot block each other.
            $order = Order::lockForUpdate()->findOrFail($kiosk->order_id);
            if ($order->status === OrderStatus::Waiting) {
                // The kitchen never saw it, so nobody has to confirm that it is cancelled.
                $order->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_seen_at' => now(), 'cancel_reason' => self::NOT_PAID]);
            }
            KioskOrder::whereKey($kiosk->id)->where('state', KioskOrder::WAITING)->update(['state' => KioskOrder::CLOSED]);
        });
        $this->loyalty->giveBack($kiosk);
    }

    private function close(KioskOrder $kiosk): void
    {
        if (KioskOrder::whereKey($kiosk->id)->where('state', KioskOrder::PAYING)->update(['state' => KioskOrder::CLOSED])) {
            $this->loyalty->giveBack($kiosk);
        }
        $kiosk->refresh();
    }

    /**
     * Two orders in the same second want the same number; the second one tries the next.
     *
     * @template T
     *
     * @param  callable(): T  $store
     * @param  (callable(): ?T)|null  $existing
     * @return T
     */
    private function retrying(callable $store, ?callable $existing = null): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $store();
            } catch (UniqueConstraintViolationException $e) {
                if ($found = $existing ? $existing() : null) {
                    return $found;
                }
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    private function repeated(Shop $shop, string $uuid, string $hash): ?KioskOrder
    {
        $kiosk = KioskOrder::where('shop_id', $shop->id)->where('client_uuid', $uuid)->first();
        if ($kiosk && ! hash_equals($kiosk->request_hash, $hash)) {
            throw new PosException('This order was already sent. Start a new one.', 'already_sent', 409);
        }

        return $kiosk;
    }
}
