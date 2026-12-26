<?php

namespace App\Observers;

use App\Enums\OrderSource;
use App\Models\Order;
use App\Services\LoyaltyService;

/** Keeps loyalty points in step with an online order, whichever screen completes, pays or cancels it. */
class RewardCustomer
{
    public function __construct(private LoyaltyService $loyalty) {}

    public function updated(Order $order): void
    {
        if ($order->order_source !== OrderSource::Pos && $order->wasChanged(['status', 'payment_status'])) {
            $this->loyalty->sync($order);
        }
    }
}
