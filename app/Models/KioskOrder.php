<?php

namespace App\Models;

use App\Support\Decimal;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A checkout at a kiosk. The sale itself is $order, which exists from the moment the shop has something to do with it. */
class KioskOrder extends ShopModel
{
    /** The customer is at the card reader. There is no order yet. */
    public const PAYING = 'paying';

    /** To be paid at the counter. The till shows it, the kitchen does not. */
    public const WAITING = 'waiting';

    public const DONE = 'done';

    /** Never paid. */
    public const CLOSED = 'closed';

    protected function casts(): array
    {
        return ['priced' => 'array', 'discount_amount' => 'decimal:2', 'total_amount' => 'decimal:2', 'expires_at' => 'datetime', 'points_spent' => 'integer', 'points_returned' => 'boolean', 'points_rate' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function chargePence(): int
    {
        return Decimal::toPence($this->total_amount);
    }
}
