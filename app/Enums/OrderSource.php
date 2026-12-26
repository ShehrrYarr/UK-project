<?php

namespace App\Enums;

enum OrderSource: string
{
    case Pos = 'pos';
    case Online = 'online';
    case Delivery = 'delivery';
}
