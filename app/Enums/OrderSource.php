<?php

namespace App\Enums;

enum OrderSource: string
{
    case Pos = 'pos';
    case Online = 'online';
    case Delivery = 'delivery';
    case Kiosk = 'kiosk';

    /** @return array<string, string> for a dropdown */
    public static function options(): array
    {
        return array_column(array_map(fn (self $source) => [$source->value, $source->label()], self::cases()), 1, 0);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pos => 'Till',
            self::Online => 'Online, pickup',
            self::Delivery => 'Online, delivery',
            self::Kiosk => 'Kiosk',
        };
    }
}
