<?php

namespace App\Enums;

enum OnlineOrderState: string
{
    case AwaitingPayment = 'awaiting_payment';
    case Placed = 'placed'; // waiting for the shop
    case Accepted = 'accepted'; // the kitchen order has the status from here on
    case Rejected = 'rejected';
    case Expired = 'expired'; // nobody accepted it, or it was never paid

    public function isClosedWithoutOrder(): bool
    {
        return $this === self::Rejected || $this === self::Expired;
    }
}
