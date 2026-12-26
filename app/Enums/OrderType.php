<?php

namespace App\Enums;

enum OrderType: string
{
    case EatIn = 'eat_in';
    case Takeaway = 'takeaway';
}
