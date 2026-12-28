<?php

namespace App\Services;

use App\Couriers\CourierFactory;
use App\Couriers\CourierFailed;
use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Exceptions\PosException;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/** Gets an accepted order to the customer, with the shop's own driver or a delivery company. */
class DeliveryService
{
    /** A delivery company's updates can arrive out of order; only later steps count. */
    private const PROGRESS = ['booking' => 0, 'pending' => 1, 'pickup' => 2, 'pickup_complete' => 3, 'dropoff' => 4, 'delivered' => 5, 'returned' => 5, 'canceled' => 5];

    public function __construct(private CourierFactory $couriers) {}

    public function assign(OnlineOrder $online, ?User $driver): void
    {
        DB::transaction(function () use ($online, $driver) {
            $online = $this->lock($online);
            if ($online->hasCourier()) {
                throw new PosException('A courier is already booked. Cancel it first.', 'courier_booked', 409);
            }
            if ($driver && ($driver->role !== UserRole::Driver || ! $driver->is_active || ! $driver->canAccessShop($online->shop))) {
                throw new PosException('This person cannot deliver for this shop.', 'driver_invalid');
            }
            $online->update(['driver_id' => $driver?->id]);
        });
    }

    /** The food has left the shop, so it is also done for the kitchen. */
    public function leave(OnlineOrder $online): void
    {
        DB::transaction(function () use ($online) {
            $online = $this->lock($online);
            $this->complete($online->order);
        });
    }

    public function deliver(OnlineOrder $online): void
    {
        DB::transaction(function () use ($online) {
            $online = $this->lock($online);
            $this->complete($online->order);
            $online->update(['delivered_at' => now()]);
        });
    }

    /** @return array{id: string, fee: int, minutes: ?int, name: string} */
    public function quote(OnlineOrder $online): array
    {
        $this->requireBookable($online);
        $courier = $this->couriers->current() ?? throw new PosException('No delivery company is connected.', 'no_courier');
        try {
            return $courier->quote($online) + ['name' => $courier->name()];
        } catch (CourierFailed $e) {
            throw new PosException($e->getMessage(), 'courier_failed', 502);
        }
    }

    public function book(OnlineOrder $online, string $quoteId): OnlineOrder
    {
        $courier = $this->couriers->current() ?? throw new PosException('No delivery company is connected.', 'no_courier');
        // Claimed first, so two people pressing the button cannot book two couriers.
        $online = DB::transaction(function () use ($online, $courier) {
            $online = $this->lock($online);
            $this->requireBookable($online);
            $online->update(['courier' => $courier->key(), 'courier_status' => 'booking', 'courier_problem' => null, 'driver_id' => null]);

            return $online;
        });

        try {
            $delivery = $courier->book($online, $quoteId, "{$online->token}-{$online->courier_tries}");
        } catch (CourierFailed $e) {
            // After a lost answer the next try repeats the same booking; a clear "no" makes it a new one.
            $online->update(['courier' => null, 'courier_status' => null, 'courier_tries' => $online->courier_tries + ($e->unsure ? 0 : 1), 'courier_problem' => mb_substr($e->getMessage(), 0, 255)]);
            throw new PosException($e->getMessage().($e->unsure ? ' It may still have been booked: press the button again before sending a driver.' : ''), 'courier_failed', 502);
        }
        $online->update(['courier_ref' => $delivery['ref']]);
        $this->update($online, $delivery);

        return $online->refresh();
    }

    public function cancelCourier(OnlineOrder $online): void
    {
        if (! $online->hasCourier() || $online->courier_ref === null) {
            throw new PosException('There is no courier to cancel.', 'no_courier', 409);
        }
        try {
            $this->couriers->named($online->courier)->cancel($online->courier_ref);
        } catch (CourierFailed $e) {
            throw new PosException($e->getMessage(), 'courier_failed', 502);
        }
        $this->release($online, 'The courier was cancelled.');
    }

    /**
     * Applies what the delivery company says about a booking.
     *
     * @param  array{ref: string, status: string, url: ?string, fee: ?int, name: ?string, phone: ?string}  $delivery
     */
    public function update(OnlineOrder $online, array $delivery): void
    {
        DB::transaction(function () use ($online, $delivery) {
            $online = OnlineOrder::with(['shop', 'order'])->lockForUpdate()->findOrFail($online->id);
            $new = self::PROGRESS[$delivery['status']] ?? null;
            if ($online->courier_ref !== $delivery['ref'] || $new === null || $new < (self::PROGRESS[$online->courier_status] ?? 0) || $online->delivered_at) {
                return;
            }
            $online->update([
                'courier_status' => $delivery['status'], 'courier_url' => $this->safeUrl($delivery['url']) ?? $online->courier_url,
                'courier_name' => $delivery['name'] ?? $online->courier_name, 'courier_phone' => $delivery['phone'] ?? $online->courier_phone,
                'courier_fee' => $delivery['fee'] === null ? $online->courier_fee : Decimal::fromPence($delivery['fee']),
            ]);
            match ($delivery['status']) {
                'pickup_complete', 'dropoff' => $this->complete($online->order),
                'delivered' => [$this->complete($online->order), $online->update(['delivered_at' => now()])],
                'canceled' => $this->release($online, 'The courier cancelled. Book another one or send a driver.'),
                'returned' => $this->release($online, 'The courier could not deliver and brought the food back.'),
                default => null,
            };
        });
    }

    /** Asks about running deliveries, for when a message from the company never arrived. */
    public function tend(?int $shopId = null): void
    {
        // The server stopped in the middle of a booking. Trying again repeats the same one.
        OnlineOrder::when($shopId, fn ($query) => $query->where('shop_id', $shopId))->whereNull('delivered_at')->whereNotNull('courier')
            ->where('courier_status', 'booking')->whereNull('courier_ref')
            ->where('updated_at', '<', now()->subMinutes(2))->update(['courier' => null, 'courier_status' => null, 'courier_problem' => 'Booking the courier was interrupted. Please book again.']);

        $running = OnlineOrder::with(['shop', 'order'])->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->whereNull('delivered_at')->whereNotNull('courier')->whereNotNull('courier_ref')->where('updated_at', '<', now()->subMinute())->limit(20)->get();
        foreach ($running as $online) {
            $online->touch();
            try {
                if ($online->isCancelled()) {
                    $this->cancelCourier($online);
                } else {
                    $this->update($online, $this->couriers->named($online->courier)->find($online->courier_ref));
                }
            } catch (CourierFailed|PosException $e) {
                $online->update(['courier_problem' => mb_substr($e->getMessage(), 0, 255)]);
            }
        }
    }

    private function complete(Order $order): void
    {
        if (! in_array($order->status, [OrderStatus::Completed, OrderStatus::Cancelled], true)) {
            $order->update(['status' => OrderStatus::Completed, 'completed_at' => now()]);
        }
    }

    private function release(OnlineOrder $online, string $why): void
    {
        $online->update(['courier' => null, 'courier_status' => null, 'courier_ref' => null, 'courier_url' => null, 'courier_name' => null, 'courier_phone' => null, 'courier_fee' => null,
            'courier_tries' => $online->courier_tries + 1, 'courier_problem' => $why]);
    }

    private function requireBookable(OnlineOrder $online): void
    {
        if ($online->hasCourier()) {
            throw new PosException('A courier is already booked for this order.', 'courier_booked', 409);
        }
        if ($online->payment_method !== 'card') {
            throw new PosException('A courier cannot take payment, so only orders paid online can be sent with one.', 'not_paid');
        }
    }

    private function lock(OnlineOrder $online): OnlineOrder
    {
        $online = OnlineOrder::with(['shop'])->lockForUpdate()->findOrFail($online->id);
        $online->setRelation('order', $online->order_id ? Order::lockForUpdate()->findOrFail($online->order_id) : null);
        if (! $online->isDelivery() || $online->state !== OnlineOrderState::Accepted || $online->delivered_at || $online->isCancelled()) {
            throw new PosException('This order is not waiting for delivery.', 'not_deliverable', 409);
        }

        return $online;
    }

    private function safeUrl(?string $url): ?string
    {
        return $url !== null && str_starts_with($url, 'https://') && strlen($url) <= 500 ? $url : null;
    }
}
