<?php

namespace App\Models;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends ShopModel
{
    protected function casts(): array
    {
        return [
            'order_source' => OrderSource::class,
            'order_type' => OrderType::class,
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'business_date' => 'date',
            'prices_include_vat' => 'boolean',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'placed_at' => 'datetime',
            'synced_at' => 'datetime',
            'stock_deducted_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancel_seen_at' => 'datetime',
        ];
    }

    public function typeLabel(): string
    {
        return match (true) {
            $this->order_source === OrderSource::Delivery => 'Delivery',
            $this->order_source === OrderSource::Online => 'Pickup',
            $this->order_type === OrderType::EatIn => 'Eat-In',
            default => 'Takeaway',
        };
    }

    /** Leaves out orders cancelled before payment and kiosk orders not paid yet; refunds are reported separately. */
    public function scopeCountsAsSale(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNotIn('orders.status', [OrderStatus::Cancelled, OrderStatus::Waiting])
            ->orWhereIn('orders.payment_status', [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded]));
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function fees(): HasMany
    {
        return $this->hasMany(OrderFee::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function online(): HasOne
    {
        return $this->hasOne(OnlineOrder::class);
    }

    public function kiosk(): HasOne
    {
        return $this->hasOne(KioskOrder::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
