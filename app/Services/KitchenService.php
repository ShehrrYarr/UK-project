<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** The kitchen's orders and steps, for the website's screen and the Fryline Kitchen app. Call it with the shop set. */
class KitchenService
{
    /** The order each step moves through. */
    private const STEPS = [OrderStatus::Pending, OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Completed];

    /** After this a cancellation nobody noticed is of no use to a kitchen. */
    private const CANCELLED_HOURS = 12;

    private const WITH = ['items', 'refunds', 'online'];

    /** @return Collection<int, Order> everything still to do and what was finished in the last hour, oldest first */
    public function orders(): Collection
    {
        return Order::with(self::WITH)
            ->where(fn ($q) => $q->whereIn('status', [OrderStatus::Pending, OrderStatus::Preparing, OrderStatus::Ready])
                ->orWhere(fn ($q) => $q->where('status', OrderStatus::Completed)->where('completed_at', '>=', now()->subHour())))
            ->orderBy('placed_at')->orderBy('id')->get();
    }

    /** @return Collection<int, Order> cancelled while the kitchen had them, and nobody has pressed OK yet */
    public function cancelled(): Collection
    {
        return Order::with(self::WITH)->where('status', OrderStatus::Cancelled)->whereNull('cancel_seen_at')
            ->where('cancelled_at', '>=', now()->subHours(self::CANCELLED_HOURS))->orderBy('placed_at')->orderBy('id')->get();
    }

    /**
     * Moves an order one step on (1) or back (-1). $from is what the screen showed, so two screens
     * tapping at once move an order only one step. The answer is the order as it is now.
     */
    public function move(int $id, string $from, int $by): Order
    {
        return DB::transaction(function () use ($id, $from, $by) {
            $order = Order::lockForUpdate()->findOrFail($id);
            $step = array_search($order->status, self::STEPS, true);
            $to = $step === false ? null : (self::STEPS[$step + ($by > 0 ? 1 : -1)] ?? null);
            if ($to !== null && $order->status->value === $from) {
                $order->update(['status' => $to, 'completed_at' => $to === OrderStatus::Completed ? now() : null]);
            }

            return $order;
        })->load(self::WITH);
    }

    /** Someone in the kitchen pressed OK on a cancelled order, so it leaves every screen. */
    public function markCancelledSeen(int $id): void
    {
        $order = Order::findOrFail($id);
        if ($order->status === OrderStatus::Cancelled && $order->cancel_seen_at === null) {
            $order->update(['cancel_seen_at' => now()]);
        }
    }
}
