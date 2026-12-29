<?php

namespace App\Support;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\OnlineOrder;

/** What a customer sees about their order. */
class TrackedOrder
{
    public function __construct(public readonly OnlineOrder $online) {}

    /** awaiting_payment | placed | accepted | preparing | ready | out | done | cancelled */
    public function stage(): string
    {
        return match (true) {
            $this->online->isCancelled(), $this->wasRefundedOnTheWay() => 'cancelled',
            $this->online->state !== OnlineOrderState::Accepted => $this->online->state->value,
            default => match ($this->online->order->status) {
                OrderStatus::Preparing => 'preparing',
                OrderStatus::Ready => 'ready',
                OrderStatus::Completed => $this->online->isDelivery() && ! $this->online->delivered_at ? 'out' : 'done',
                default => 'accepted',
            },
        };
    }

    public function key(): string
    {
        return implode('|', [$this->stage(), $this->online->payment_state, $this->online->order?->payment_status->value, $this->online->due_at?->getTimestamp(), $this->online->courier_status, $this->online->courier_url, $this->online->driver_id]);
    }

    public function isFinished(): bool
    {
        return in_array($this->stage(), ['done', 'cancelled'], true);
    }

    public function headline(): string
    {
        $delivery = $this->online->isDelivery();

        return match ($this->stage()) {
            'awaiting_payment' => 'Waiting for your payment',
            'placed' => 'Order sent',
            'accepted' => 'Order confirmed',
            'preparing' => 'We are making your food',
            'ready' => $delivery ? 'Your food is ready to go' : 'Ready to pick up',
            'out' => 'On its way',
            'done' => $delivery ? 'Delivered' : 'Picked up',
            default => 'Order cancelled',
        };
    }

    public function detail(): string
    {
        $shop = $this->online->shop->name;
        $due = $this->online->due_at ? local_time($this->online->due_at, 'H:i') : null;

        return match ($this->stage()) {
            'awaiting_payment' => 'Your order goes to the shop once your card payment is approved.',
            'placed' => "{$shop} has your order and will confirm it in a moment. Keep this page open.",
            'accepted', 'preparing' => $this->online->isDelivery() ? "It should be with you around {$due}." : "It should be ready around {$due}.",
            'ready' => $this->online->isDelivery() ? "It will leave {$shop} shortly." : "Your food is waiting for you at {$shop}.",
            'out' => ($this->courierName() ?? 'Your driver')." has your food. It should be with you around {$due}.",
            'done' => 'Thank you, and enjoy your meal.',
            default => $this->cancelled(),
        };
    }

    /** @return list<array{string, bool}> name and whether it has been reached */
    public function steps(): array
    {
        $delivery = $this->online->isDelivery();
        $names = ['placed' => 'Sent', 'accepted' => 'Confirmed', 'preparing' => 'Cooking', 'ready' => 'Ready']
            + ($delivery ? ['out' => 'On its way', 'done' => 'Delivered'] : ['done' => 'Picked up']);
        $reached = array_search($this->stage(), array_keys($names), true);

        return array_map(fn (string $name, int $i) => [$name, $reached !== false && $i <= $reached], array_values($names), array_keys(array_keys($names)));
    }

    public function payment(): string
    {
        $online = $this->online;
        if ($online->payment_method !== 'card') {
            $paid = $online->order && $online->order->payment_status !== PaymentStatus::Unpaid;

            if (! $paid && $online->isCancelled()) {
                return 'Nothing to pay';
            }

            return $paid ? 'Paid' : ($online->isDelivery() ? 'Pay when it arrives' : 'Pay when you pick up');
        }

        return match (true) {
            $online->order?->payment_status === PaymentStatus::Refunded => 'Refunded to your card',
            $online->order?->payment_status === PaymentStatus::PartiallyRefunded => 'Paid by card, partly refunded',
            $online->payment_state === 'captured' => 'Paid by card',
            $online->isCancelled() => 'Your card was not charged',
            $online->payment_state === 'authorised' => 'Card approved. You are charged when the shop confirms',
            default => 'Not paid yet',
        };
    }

    /**
     * Everything in a line of a priced basket, so for a meal also what is in its dishes.
     *
     * @param  array<string, mixed>  $line
     * @return list<string>
     */
    public static function allergens(array $line): array
    {
        return array_values(array_unique(array_merge($line['allergens'], ...array_column($line['components'], 'allergens'))));
    }

    /**
     * The chosen extras of a line, and for a meal its dishes with how many are in one meal.
     *
     * @param  array<string, mixed>  $line
     * @return list<string>
     */
    public static function extras(array $line): array
    {
        $dishes = [];
        foreach ($line['components'] as $part) {
            $name = $part['name'].($part['modifiers'] ? ' ('.implode(', ', array_column($part['modifiers'], 'name')).')' : '');
            $dishes[$name] = ($dishes[$name] ?? 0) + intdiv($part['quantity'], $line['quantity']);
        }

        return [...array_column($line['modifiers'], 'name'), ...array_map(fn (string $name, int $count) => $count > 1 ? "{$count} x {$name}" : $name, array_map(strval(...), array_keys($dishes)), $dishes)];
    }

    /** For a month after it was handed over, and once. Load the review first. */
    public function canBeReviewed(): bool
    {
        return $this->stage() === 'done' && $this->online->review === null && $this->online->accepted_at->gt(now()->subDays(30));
    }

    /** Only a first name: customers do not need more. */
    public function courierName(): ?string
    {
        $name = $this->online->courier_name ?? $this->online->driver?->name;

        return $name ? explode(' ', trim($name))[0] : null;
    }

    private function wasRefundedOnTheWay(): bool
    {
        return $this->online->isDelivery() && ! $this->online->delivered_at && $this->online->order?->payment_status === PaymentStatus::Refunded;
    }

    private function cancelled(): string
    {
        $reason = $this->online->state->isClosedWithoutOrder() ? (string) $this->online->close_reason : "{$this->online->shop->name} had to cancel this order.";
        $money = $this->online->payment_method === 'card'
            ? ($this->online->payment_state === 'captured' ? ' The money goes back to your card, which can take 5 to 10 days.' : ' You have not been charged. Your bank may show the amount as pending for a few days.')
            : '';

        return rtrim($reason, '.').'.'.$money;
    }
}
