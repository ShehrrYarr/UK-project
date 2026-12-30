<?php

namespace App\Enums;

enum UserRole: string
{
    case God = 'god';
    case SuperAdmin = 'super_admin';
    case ShopAdmin = 'shop_admin';
    case Cashier = 'cashier';
    case Kitchen = 'kitchen';
    case Driver = 'driver';
    case Staff = 'staff'; // only marks attendance in the staff app

    /** Roles limited to the shops they are assigned to. */
    public function isShopLevel(): bool
    {
        return in_array($this, [self::ShopAdmin, self::Cashier, self::Kitchen, self::Driver, self::Staff], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::God => 'Platform Owner',
            self::SuperAdmin => 'Super Admin',
            self::ShopAdmin => 'Shop Admin',
            self::Cashier => 'Cashier',
            self::Kitchen => 'Kitchen',
            self::Driver => 'Driver',
            self::Staff => 'Staff',
        };
    }
}
