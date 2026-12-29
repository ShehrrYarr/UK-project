<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PosException;
use App\Models\KioskOrder;
use App\Models\MenuItem;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\OrderFee;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\User;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class OrderService
{
    /** An offline order older than this has been eaten, so it skips the kitchen screen. */
    private const KITCHEN_MINUTES = 10;

    public function __construct(
        private MenuCatalog $menus,
        private OrderPricer $pricer,
        private InventoryService $inventory,
        private ShiftService $shifts,
    ) {}

    /**
     * Stores a sale from a till. Safe to repeat: the same uuid is only ever stored once.
     *
     * @param  array<string, mixed>  $data  validated by OrderRequest rules in PosController
     */
    public function place(Shop $shop, array $data, User $cashier): Order
    {
        if ($existing = $this->find($shop, $data['uuid'])) {
            return $existing;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => $this->store($shop, $data, $cashier), attempts: 3);
            } catch (UniqueConstraintViolationException $e) {
                // Another request stored this order, or took its number, a moment ago.
                if ($existing = $this->find($shop, $data['uuid'])) {
                    return $existing;
                }
                if ($attempt >= 3) {
                    throw $e;
                }
            } catch (InsufficientStockException $e) {
                throw new PosException($e->getMessage(), 'out_of_stock');
            }
        }
    }

    /** @param  list<array{method: string, amount: int, tendered: ?int}>  $payments  in pence */
    public function pay(Order $order, Shift $shift, array $payments, User $cashier): Order
    {
        return DB::transaction(function () use ($order, $shift, $payments, $cashier) {
            $shift = $this->shifts->lockOpen($shift);
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->payment_status !== PaymentStatus::Unpaid || $order->status === OrderStatus::Cancelled) {
                throw new PosException('This order is already paid or cancelled.', 'not_payable', 409);
            }
            if (OnlineOrder::where('order_id', $order->id)->where('payment_method', 'card')->exists()) {
                throw new PosException('This order was paid by card online. The money is on its way.', 'not_payable', 409);
            }
            $this->storePayments($order, $shift, $payments, $cashier, now()->toImmutable());
            // An online or kiosk order belongs to the shift that takes its money.
            $changes = ['payment_status' => PaymentStatus::Paid, 'shift_id' => $order->shift_id ?? $shift->id];
            if ($order->status !== OrderStatus::Waiting) {
                $order->update($changes);

                return $order;
            }

            // From a kiosk: it becomes a sale now, and the kitchen's clock starts.
            $order->update($changes + ['status' => OrderStatus::Pending, 'placed_at' => now(), 'created_by' => $cashier->id]);
            KioskOrder::where('order_id', $order->id)->update(['state' => KioskOrder::DONE]);
            try {
                $this->deductStock($order, $cashier);
            } catch (InsufficientStockException $e) {
                throw new PosException($e->getMessage(), 'out_of_stock');
            }

            return $order;
        });
    }

    /**
     * Stores a priced order with its lines and fees. Call it inside a transaction, then deductStock().
     *
     * @param  array<string, mixed>  $attributes  everything except the money
     * @param  array<string, mixed>  $priced  from OrderPricer
     */
    public function record(array $attributes, array $priced): Order
    {
        $order = Order::create($attributes + [
            // A promo code is not one of the till's discounts, so it only leaves its name.
            'discount_id' => is_int($priced['discount_id']) ? $priced['discount_id'] : null, 'discount_name' => $priced['discount_name'],
            'subtotal' => Decimal::fromPence($priced['subtotal']), 'discount_amount' => Decimal::fromPence($priced['discount']), 'fee_amount' => Decimal::fromPence($priced['fees_total']),
            'net_amount' => Decimal::fromPence($priced['net']), 'vat_amount' => Decimal::fromPence($priced['vat']), 'total_amount' => Decimal::fromPence($priced['total']),
        ]);

        foreach ($priced['lines'] as $line) {
            $parent = $this->storeLine($order, $line);
            foreach ($line['components'] as $component) {
                $this->storeLine($order, $component, $parent->id);
            }
        }
        foreach ($priced['fees'] as $fee) {
            OrderFee::create(['shop_id' => $order->shop_id, 'order_id' => $order->id, 'service_fee_id' => $fee['id'], 'name' => $fee['name'], 'tax_rate' => Decimal::fromPence($fee['rate']),
                'net_amount' => Decimal::fromPence($fee['net']), 'vat_amount' => Decimal::fromPence($fee['vat']), 'total_amount' => Decimal::fromPence($fee['gross'])]);
        }

        return $order;
    }

    /** @param  bool  $sold  the money was already taken, so missing stock cannot stop it any more */
    public function deductStock(Order $order, ?User $user, bool $sold = false): void
    {
        $this->inventory->deductForOrder($order, $user, $sold);
    }

    private function find(Shop $shop, string $uuid): ?Order
    {
        return Order::where('shop_id', $shop->id)->where('client_uuid', $uuid)->first();
    }

    private function store(Shop $shop, array $data, User $cashier): Order
    {
        $offline = $data['offline'];
        $review = [];
        $shift = Shift::with('till')->lockForUpdate()->findOrFail($data['shift_id']);
        if (! $offline) {
            $this->shifts->lockOpen($shift);
        }
        if ($shift->till->device_id !== $data['device_id']) {
            if (! $offline) {
                throw new PosException('This till is now used on another device.', 'till_taken', 409);
            }
            $review[] = 'Sent by a device that is no longer linked to this till.';
        }

        [$catalog, $problem] = $this->catalogFor($shop, $data['menu_hash'], $offline);
        $review[] = $problem;
        $priced = $this->pricer->price($catalog, $data);
        $placedAt = $this->placedAt($data, $shift, $review);

        if ($priced['total'] !== $data['total']) {
            if (! $offline) {
                throw new PosException('Prices have changed. Check the new total.', 'menu_changed', 409);
            }
            $review[] = 'The till charged '.Decimal::gbp(Decimal::fromPence($data['total'])).', but the menu gives '.Decimal::gbp(Decimal::fromPence($priced['total'])).'.';
        }

        $payLater = $data['payments'] === [] && $priced['total'] > 0;
        if ($payLater && ($offline || ! $shop->allow_pay_later || $data['order_type'] !== 'eat_in')) {
            throw new PosException('Take payment before sending this order.', 'payment_required');
        }

        $late = $offline && $placedAt->lt(now()->subMinutes(self::KITCHEN_MINUTES));
        $businessDate = $placedAt->setTimezone(tenant_timezone())->toDateString();
        $order = $this->record([
            'shop_id' => $shop->id, 'shift_id' => $shift->id, 'client_uuid' => $data['uuid'],
            'order_no' => $this->freeNumber($shop, $businessDate, $data['order_no']), 'business_date' => $businessDate,
            'order_type' => $data['order_type'], 'status' => $late ? OrderStatus::Completed : OrderStatus::Pending,
            'payment_status' => $payLater ? PaymentStatus::Unpaid : PaymentStatus::Paid,
            'prices_include_vat' => $catalog['prices_include_vat'], 'kitchen_notes' => $data['notes'] ?? null, 'created_by' => $cashier->id, 'placed_at' => $placedAt,
            'synced_at' => $offline ? now() : null, 'completed_at' => $late ? $placedAt : null,
        ], $priced);
        if (! $payLater) {
            $this->storePayments($order, $shift, $data['payments'], $cashier, $placedAt, strict: $priced['total'] === $data['total']);
        }

        $this->deductStock($order, $cashier);
        $this->shifts->includeLateSale($shift);
        $order->refresh();
        if ($review = array_filter($review)) {
            $order->update(['review_reason' => mb_substr(implode(' ', $review), 0, 255)]);
        }

        return $order;
    }

    /** @return array{array<string, mixed>, ?string} the menu to price with, and a problem worth reviewing */
    private function catalogFor(Shop $shop, string $hash, bool $offline): array
    {
        $current = $this->menus->current($shop);
        if ($current['hash'] === $hash) {
            return [$current['data'], null];
        }
        if (! $offline) {
            throw new PosException('The menu has changed. Check the new total.', 'menu_changed', 409);
        }
        // The sale already happened, so it is priced from the menu the till had at the time.
        $snapshot = $this->menus->snapshot($shop, $hash);

        return $snapshot ? [$snapshot, null] : [$current['data'], 'Sold from a menu version this shop never had.'];
    }

    /** @param  list<?string>  $review */
    private function placedAt(array $data, Shift $shift, array &$review): CarbonImmutable
    {
        $now = now()->toImmutable();
        if (! $data['offline']) {
            return $now;
        }

        $time = CarbonImmutable::parse($data['placed_at'])->utc();
        if ($time->gt($now->addMinutes(5)) || $time->lt($shift->opened_at->subMinutes(5))) {
            $review[] = 'The till\'s clock was wrong, so the time is when the sale arrived.';

            return $now;
        }

        return $time->min($now);
    }

    /** The printed number is kept unless another order already has it that day. */
    private function freeNumber(Shop $shop, string $businessDate, string $number): string
    {
        $taken = Order::where('shop_id', $shop->id)->where('business_date', $businessDate)->where('order_no', 'like', $number.'%')->pluck('order_no');
        for ($candidate = $number, $i = 2; $taken->contains($candidate); $i++) {
            $candidate = "{$number}-{$i}";
        }

        return $candidate;
    }

    private function storeLine(Order $order, array $line, ?int $parentId = null): OrderItem
    {
        return OrderItem::create([
            'shop_id' => $order->shop_id, 'order_id' => $order->id, 'parent_id' => $parentId, 'type' => $line['type'],
            // The item may have been deleted since an offline sale; its history row still exists.
            'menu_item_id' => MenuItem::withTrashed()->whereKey($line['item_id'])->value('id'), 'item_name' => $line['name'],
            'quantity' => $line['quantity'], 'unit_price' => Decimal::fromPence($line['unit_price']), 'discount_amount' => Decimal::fromPence($line['discount']),
            'tax_name' => $line['tax_name'], 'tax_rate' => $line['rate'] === null ? null : Decimal::fromPence($line['rate']),
            'net_amount' => Decimal::fromPence($line['net']), 'vat_amount' => Decimal::fromPence($line['vat']), 'line_total' => Decimal::fromPence($line['gross']),
            'modifiers_json' => array_map(fn (array $modifier) => ['id' => $modifier['id'], 'name' => $modifier['name'], 'price' => Decimal::fromPence($modifier['price']),
                'action' => $modifier['action'], 'ingredient_id' => $modifier['ingredient_id'], 'ingredient_qty' => $modifier['ingredient_qty']], $line['modifiers']),
            'allergens_json' => $line['allergens'], 'notes' => $line['notes'],
        ]);
    }

    /** @param  bool  $strict  false only for a synced sale that is already marked for review */
    private function storePayments(Order $order, Shift $shift, array $payments, User $cashier, CarbonImmutable $paidAt, bool $strict = true): void
    {
        if ($strict && array_sum(array_column($payments, 'amount')) !== Decimal::toPence($order->total_amount)) {
            throw new PosException('The payments do not add up to the order total.', 'payment_mismatch');
        }
        foreach ($payments as $payment) {
            $tendered = $payment['method'] === 'cash' ? ($payment['tendered'] ?? $payment['amount']) : null;
            if ($tendered !== null && $tendered < $payment['amount']) {
                throw new PosException('The cash received is less than the amount due.', 'payment_mismatch');
            }
            Payment::create([
                'shop_id' => $order->shop_id, 'order_id' => $order->id, 'shift_id' => $shift->id, 'method' => $payment['method'],
                'amount' => Decimal::fromPence($payment['amount']), 'tendered' => $tendered === null ? null : Decimal::fromPence($tendered),
                'change_given' => Decimal::fromPence($tendered === null ? 0 : $tendered - $payment['amount']), 'created_by' => $cashier->id, 'paid_at' => $paidAt,
            ]);
        }
    }
}
