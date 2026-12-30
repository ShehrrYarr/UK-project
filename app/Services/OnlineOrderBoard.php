<?php

namespace App\Services;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Exceptions\PosException;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\Shop;
use App\Support\Decimal;
use App\Support\OnlineOrderAlerts;
use App\Support\Receipt;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** The till app's page of online orders: those in progress and what was finished today. New ones are in OnlineOrderAlerts. Call it with the shop set. */
class OnlineOrderBoard
{
    private const FINISHED_SHOWN = 50;

    private const WITH = ['order.items', 'order.fees', 'order.payments', 'order.refunds.creator', 'order.creator', 'order.shop', 'order.tenant', 'order.online'];

    public function __construct(private DeliveryService $deliveries) {}

    /** @return array<string, mixed> */
    public function show(Shop $shop): array
    {
        $active = OnlineOrder::with(self::WITH)->inProgress()->orderBy('due_at')->orderBy('id')->get();
        $finished = OnlineOrder::with(self::WITH)->where('placed_at', '>=', now(tenant_timezone())->startOfDay()->utc())->where('state', '!=', OnlineOrderState::Placed)
            ->whereNotIn('id', $active->modelKeys())->latest('placed_at')->latest('id')->limit(self::FINISHED_SHOWN)->get();
        $describe = fn (Collection $orders) => $orders->map($this->describe(...))->values()->all();

        return [
            'active' => $describe($active),
            'finished' => $describe($finished),
            'auto_accept' => $shop->auto_accept,
            'paused_until' => $shop->isPaused() ? local_time($shop->online_paused_until, 'H:i') : null,
        ];
    }

    /** Staff pressed one of the buttons in steps(). Two tills pressing at once move an order only one step. */
    public function move(int $id, string $to): OnlineOrder
    {
        DB::transaction(function () use ($id, $to) {
            $online = OnlineOrder::lockForUpdate()->findOrFail($id);
            $online->setRelation('order', $online->order_id ? Order::lockForUpdate()->findOrFail($online->order_id) : null);
            if (! in_array($to, $this->steps($online), true)) {
                throw new PosException('This order has already moved on. The list has been updated.', 'not_possible', 409);
            }
            match ($to) {
                'ready' => $online->order->update(['status' => OrderStatus::Ready, 'completed_at' => null]),
                'collected' => $online->order->update(['status' => OrderStatus::Completed, 'completed_at' => now()]),
                'out' => $this->deliveries->leave($online),
                'delivered' => $this->deliveries->deliver($online),
            };
            $online->markSeen();
        }, attempts: 3);

        return OnlineOrder::with(self::WITH)->findOrFail($id);
    }

    /** @return array<string, mixed> an accepted or closed order */
    public function describe(OnlineOrder $online): array
    {
        $steps = $this->steps($online);
        $stage = $this->stage($online);

        return OnlineOrderAlerts::describe($online) + [
            'stage' => $stage,
            'placed' => local_time($online->placed_at, 'H:i'),
            'late' => ! in_array($stage, ['done', 'cancelled', 'rejected', 'expired'], true) && $online->due_at->isPast(),
            'reason' => $online->state->isClosedWithoutOrder() ? $online->close_reason : $online->order?->cancel_reason,
            'steps' => $steps,
            'tip' => Decimal::toPence($online->tip_amount ?? '0'),
            'receipt' => $online->order ? Receipt::for($online->order) : null,
        ];
    }

    private function stage(OnlineOrder $online): string
    {
        return match (true) {
            $online->state->isClosedWithoutOrder() => $online->state->value,
            $online->order === null => 'waiting',
            $online->order->status === OrderStatus::Pending => 'accepted',
            $online->order->status === OrderStatus::Completed => $online->isOnItsWay() ? 'out' : 'done',
            default => $online->order->status->value,
        };
    }

    /** @return list<string> what staff can do next. A courier's own messages do the rest. */
    private function steps(OnlineOrder $online): array
    {
        return match ($this->stage($online)) {
            'accepted', 'preparing' => ['ready'],
            'ready' => match (true) {
                ! $online->isDelivery() => ['collected'],
                $online->hasCourier() => [],
                default => ['out'],
            },
            'out' => $online->hasCourier() ? [] : ['delivered'],
            default => [],
        };
    }
}
