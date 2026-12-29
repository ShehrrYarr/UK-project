<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** From a kiosk, to be paid at the counter. No sale yet, so the kitchen, the stock and the reports leave it out. */
    case Waiting = 'waiting';
    case Pending = 'pending';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
