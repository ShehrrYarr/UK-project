<?php

namespace App\Models;

use App\Enums\OnlineOrderState;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OnlineOrder extends ShopModel
{
    /** Ready-made answers for staff; they can also type their own. */
    public const REJECT_REASONS = ['Sorry, we are too busy right now', 'Sorry, we have run out of something in your order', 'Sorry, we are closing early today'];

    public const REJECTED_MESSAGE = 'Order rejected. The customer is told, and any card payment is released.';

    private const IN_PROGRESS_DAYS = 3;

    /** What the customer ordered with (placed_with). Orders from before 30 December 2026 do not know. */
    public const WITH_WEBSITE = 'web';

    public const WITH_APP = 'app';

    protected function casts(): array
    {
        return [
            'state' => OnlineOrderState::class, 'cart' => 'array', 'priced' => 'array',
            'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'delivery_fee' => 'decimal:2', 'total_amount' => 'decimal:2', 'tip_amount' => 'decimal:2',
            'tip_refunded' => 'boolean', 'latitude' => 'float', 'longitude' => 'float', 'minutes' => 'integer',
            'placed_at' => 'datetime', 'accept_by' => 'datetime', 'accepted_at' => 'datetime', 'seen_at' => 'datetime', 'due_at' => 'datetime', 'closed_at' => 'datetime',
            'delivered_at' => 'datetime', 'courier_fee' => 'decimal:2', 'courier_tries' => 'integer', 'told' => 'array',
            'points_spent' => 'integer', 'points_returned' => 'boolean', 'points_rate' => 'integer',
        ];
    }

    /** Still waiting for the customer, the shop, a card payment to settle, or a courier. */
    public function scopeUnfinished(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('state', [OnlineOrderState::AwaitingPayment, OnlineOrderState::Placed])
            ->orWhere(fn (Builder $q) => $q->where('payment_method', 'card')->whereIn('payment_state', ['pending', 'authorised']))
            ->orWhere(fn (Builder $q) => $q->whereNotNull('courier')->whereNull('delivered_at')));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** The account its card payment was made to, which is also where a refund comes from. */
    public function stripeAccount(): BelongsTo
    {
        return $this->belongsTo(StripeAccount::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id')->withTrashed();
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /** Booked, or being booked right now. */
    public function hasCourier(): bool
    {
        return $this->courier !== null;
    }

    /**
     * Accepted, and not yet collected, delivered, cancelled or fully refunded. An order nobody finished leaves
     * the screens after a few days; without that limit, every refresh would go through all orders the shop ever had.
     */
    public function scopeInProgress(Builder $query): void
    {
        $query->where('state', OnlineOrderState::Accepted)->where('due_at', '>', now()->subDays(self::IN_PROGRESS_DAYS))->whereNull('delivered_at')
            ->whereHas('order', fn (Builder $q) => $q->where('status', '!=', OrderStatus::Cancelled)->where('payment_status', '!=', PaymentStatus::Refunded)
                ->where(fn (Builder $q) => $q->where('order_source', OrderSource::Delivery)->orWhere('status', '!=', OrderStatus::Completed)));
    }

    /** Deliveries of the last days that nobody has marked as delivered. */
    public function scopeNotDelivered(Builder $query): void
    {
        $query->where('service', 'delivery')->where('state', OnlineOrderState::Accepted)->whereNull('delivered_at')->where('due_at', '>', now()->subDays(self::IN_PROGRESS_DAYS));
    }

    /** Left the shop, and nobody has marked it as delivered yet. */
    public function isOnItsWay(): bool
    {
        return $this->isDelivery() && $this->order?->status === OrderStatus::Completed && $this->order->payment_status !== PaymentStatus::Refunded
            && $this->delivered_at === null && $this->due_at?->gt(now()->subDays(self::IN_PROGRESS_DAYS));
    }

    /** @return array{string, string} what staff are told right after accepting, and the kind of message */
    public function acceptedMessage(): array
    {
        return $this->payment_error
            ? ["Accepted as {$this->order->order_no}, but the card payment has not gone through yet. It is tried again every minute.", 'warning']
            : ["Accepted as {$this->order->order_no}. The kitchen has it.", 'success'];
    }

    /** Staff noticed an automatically accepted order, so it stops ringing. */
    public function markSeen(): void
    {
        if ($this->state === OnlineOrderState::Accepted && $this->seen_at === null) {
            $this->update(['seen_at' => now()]);
        }
    }

    public function isDelivery(): bool
    {
        return $this->service === 'delivery';
    }

    /** What the card is charged, in pence: the order and the tip. */
    public function chargePence(): int
    {
        return Decimal::toPence($this->total_amount) + Decimal::toPence($this->tip_amount);
    }

    public function address(): string
    {
        return implode(', ', array_filter([$this->address_line1, $this->address_line2, $this->town, $this->postcode]));
    }

    public function isCancelled(): bool
    {
        return $this->state->isClosedWithoutOrder() || $this->order?->status === OrderStatus::Cancelled;
    }
}
