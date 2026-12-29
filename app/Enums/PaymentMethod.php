<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Online = 'online'; // card payment on the storefront
    case Kiosk = 'kiosk'; // card payment at a kiosk
}
