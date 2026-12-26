<?php

namespace App\Enums;

enum StockMovementType: string
{
    case Purchase = 'purchase';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferReturn = 'transfer_return';
    case SaleDeduction = 'sale_deduction';
    case SaleReturn = 'sale_return';
    case Wastage = 'wastage';
    case Adjustment = 'adjustment';
}
