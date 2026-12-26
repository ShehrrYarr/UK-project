<?php

namespace App\Models;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineOrder extends ShopModel
{
    protected function casts(): array
    {
        return [
            'state' => OnlineOrderState::class, 'cart' => 'array', 'priced' => 'array',
            'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'delivery_fee' => 'decimal:2', 'total_amount' => 'decimal:2', 'tip_amount' => 'decimal:2',
            'tip_refunded' => 'boolean', 'latitude' => 'float', 'longitude' => 'float', 'minutes' => 'integer',
            'placed_at' => 'datetime', 'accept_by' => 'datetime', 'accepted_at' => 'datetime', 'due_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    /** Still waiting for the customer, the shop, or a card payment to settle. */
    public function scopeUnfinished(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('state', [OnlineOrderState::AwaitingPayment, OnlineOrderState::Placed])
            ->orWhere(fn (Builder $q) => $q->where('payment_method', 'card')->whereIn('payment_state', ['pending', 'authorised'])));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
