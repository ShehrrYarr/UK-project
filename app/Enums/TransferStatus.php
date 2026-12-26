<?php

namespace App\Enums;

enum TransferStatus: string
{
    case Pending = 'pending';
    case Dispatched = 'dispatched';
    case Received = 'received';
    case Rejected = 'rejected';
}
