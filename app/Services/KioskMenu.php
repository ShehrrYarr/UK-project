<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\Shop;

/** The shop's menu on a kiosk: the till's prices for Eat In and Takeaway with VAT, without the dishes that are hidden there. */
class KioskMenu extends OnlineMenu
{
    public function current(Shop $shop): array
    {
        return $this->adapted($shop, 'is_on_kiosk', fn (array $item, MenuItem $settings) => ['eat_in' => $item['eat_in'], 'takeaway' => $item['takeaway']]);
    }

    protected function appPrices(array $item): array
    {
        return ['eat_in' => $item['eat_in'], 'takeaway' => $item['takeaway']];
    }
}
