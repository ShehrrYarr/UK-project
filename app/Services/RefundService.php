<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\PosException;
use App\Models\KioskOrder;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\User;
use App\Payments\GatewayFactory;
use App\Payments\Kiosk\CardReaders;
use App\Payments\PaymentFailed;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class RefundService
{
    public function __construct(private InventoryService $inventory, private ShiftService $shifts, private GatewayFactory $gateways, private CardReaders $readers, private LoyaltyService $loyalty) {}

    /**
     * Refunds whole units of order lines. Service fees go back only once everything is refunded.
     * An order paid online or by card at a kiosk is always refunded to the customer's card, whatever $method says.
     *
     * @param  array<int, int>  $quantities  units by top-level order line id
     * @param  bool  $prepared  true when the food was already made, so it counts as wastage
     */
    public function refund(Order $order, Shift $shift, array $quantities, string $method, string $reason, bool $prepared, User $cashier, User $approver): Refund
    {
        return DB::transaction(function () use ($order, $shift, $quantities, $method, $reason, $prepared, $cashier, $approver) {
            $shift = $this->shifts->lockOpen($shift);
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
                throw new PosException('Only a paid order can be refunded.', 'not_refundable', 409);
            }

            $lines = $order->items()->whereNull('parent_id')->get()->keyBy('id');
            $already = self::refundedQuantities($order);
            $quantities = array_filter($quantities);
            if ($quantities === [] || array_diff_key($quantities, $lines->all()) !== []) {
                throw new PosException('Choose what to refund.');
            }

            $amount = $vat = 0;
            $details = [];
            foreach ($quantities as $id => $quantity) {
                /** @var OrderItem $line */
                $line = $lines[$id];
                $before = $already[$id] ?? 0;
                if ($before + $quantity > $line->quantity) {
                    throw new PosException('Only '.($line->quantity - $before)." x {$line->item_name} can still be refunded.");
                }
                $part = $this->share($line->line_total, $line->quantity, $before, $quantity);
                $amount += $part;
                $vat += $this->share($line->vat_amount, $line->quantity, $before, $quantity);
                $details[] = ['order_item_id' => $id, 'name' => $line->item_name, 'quantity' => $quantity, 'amount' => Decimal::fromPence($part)];
            }

            $everything = $lines->every(fn (OrderItem $line) => ($already[$line->id] ?? 0) + ($quantities[$line->id] ?? 0) === $line->quantity);
            if ($everything) {
                // What is left of the order, which includes service fees.
                $amount = Decimal::toPence(bcsub($order->total_amount, (string) $order->refunds()->sum('amount'), 2));
                $vat = Decimal::toPence(bcsub($order->vat_amount, (string) $order->refunds()->sum('vat_amount'), 2));
            }

            $online = OnlineOrder::lockForUpdate()->where('order_id', $order->id)->where('payment_state', 'captured')->first();
            $kiosk = KioskOrder::lockForUpdate()->where('order_id', $order->id)->where('payment_state', 'approved')->first();
            $refund = Refund::create([
                'shop_id' => $order->shop_id, 'order_id' => $order->id, 'shift_id' => $shift->id, 'method' => match (true) {
                    $online !== null => PaymentMethod::Online->value, $kiosk !== null => PaymentMethod::Kiosk->value, default => $method,
                },
                'amount' => Decimal::fromPence($amount), 'vat_amount' => Decimal::fromPence($vat), 'reason' => $reason,
                'returned_to_stock' => ! $prepared, 'items_json' => $details, 'created_by' => $cashier->id, 'approved_by' => $approver->id,
            ]);
            $this->inventory->returnForOrder($order, $cashier, "Refund: {$reason}", $everything ? null : $quantities, $prepared);

            $changes = ['payment_status' => $everything ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded];
            if ($everything && $order->status !== OrderStatus::Completed) {
                // Takes it off the kitchen screen.
                $changes += ['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => $reason];
            }
            $order->update($changes);
            if ($online) {
                $this->refundOnline($online, $amount, $everything);
            }
            if ($kiosk && $amount > 0) {
                $this->refundKiosk($kiosk, $amount);
            }
            $this->loyalty->sync($order); // a second partial refund changes no column that an observer would notice

            return $refund;
        }, attempts: 3);
    }

    /** The last step before saving, so nothing is recorded when the card company says no. */
    private function refundOnline(OnlineOrder $online, int $amount, bool $everything): void
    {
        $before = Decimal::toPence((string) Refund::where('order_id', $online->order_id)->sum('amount')) - $amount;
        $tip = $everything && ! $online->tip_refunded ? Decimal::toPence($online->tip_amount) : 0;
        if ($amount + $tip === 0) {
            return;
        }
        try {
            // Trying again after a lost answer repeats this key, so the customer is refunded once.
            $this->gateways->named($online->payment_gateway)->refund($online->payment_ref, $amount + $tip, "refund-{$online->token}-{$before}-{$amount}");
        } catch (PaymentFailed $e) {
            throw new PosException("Nothing was refunded. {$e->getMessage()}", 'refund_failed', 502);
        }
        if ($tip > 0) {
            $online->update(['tip_refunded' => true]);
        }
    }

    private function refundKiosk(KioskOrder $kiosk, int $amount): void
    {
        $before = Decimal::toPence((string) Refund::where('order_id', $kiosk->order_id)->sum('amount')) - $amount;
        try {
            $this->readers->named($kiosk->gateway)->refund($kiosk->payment_ref, $amount, "refund-{$kiosk->client_uuid}-{$before}-{$amount}");
        } catch (PaymentFailed $e) {
            throw new PosException("Nothing was refunded. {$e->getMessage()}", 'refund_failed', 502);
        }
    }

    /** Cancels an order that was never paid. */
    public function cancel(Order $order, string $reason, bool $prepared, User $cashier): Order
    {
        return DB::transaction(function () use ($order, $reason, $prepared, $cashier) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->payment_status !== PaymentStatus::Unpaid || $order->status === OrderStatus::Cancelled) {
                throw new PosException('Only an unpaid order can be cancelled. Refund a paid one.', 'not_cancellable', 409);
            }
            $online = OnlineOrder::lockForUpdate()->where('order_id', $order->id)->where('payment_method', 'card')->whereNull('payment_error')->exists();
            if ($online) {
                throw new PosException('The card payment for this order is still being taken. Try again in a minute.', 'not_cancellable', 409);
            }
            // When taking the payment failed, OnlineOrderService::tend() releases the card after this.
            $this->inventory->returnForOrder($order, $cashier, "Cancelled: {$reason}", null, $prepared);
            // The kitchen never saw a kiosk order that was waiting for its payment, so nobody there has to confirm this.
            $order->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'cancel_seen_at' => $order->status === OrderStatus::Waiting ? now() : null]);
            KioskOrder::where('order_id', $order->id)->update(['state' => KioskOrder::CLOSED]);

            return $order;
        }, attempts: 3);
    }

    /** @return array<int, int> units already refunded, by order line id */
    public static function refundedQuantities(Order $order): array
    {
        $totals = [];
        $refunds = $order->relationLoaded('refunds') ? $order->refunds : $order->refunds()->get();
        foreach ($refunds as $refund) {
            foreach ($refund->items_json ?? [] as $item) {
                $totals[$item['order_item_id']] = ($totals[$item['order_item_id']] ?? 0) + $item['quantity'];
            }
        }

        return $totals;
    }

    /** Pence for the next units of a line, rounded so that all units together equal the line exactly. */
    private function share(string $pounds, int $units, int $before, int $quantity): int
    {
        $pence = Decimal::toPence($pounds);
        $upTo = fn (int $count) => intdiv(2 * $pence * $count + $units, 2 * $units);

        return $upTo($before + $quantity) - $upTo($before);
    }
}
