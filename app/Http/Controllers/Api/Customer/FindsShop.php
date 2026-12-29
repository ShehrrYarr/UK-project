<?php

namespace App\Http\Controllers\Api\Customer;

use App\Exceptions\PosException;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\ShopFinder;

/** What the controllers of the customer app share. OpenStoreForApp has already set the brand. */
trait FindsShop
{
    protected function shop(int $id): Shop
    {
        return app(ShopFinder::class)->shops()->find($id) ?? throw new PosException('This shop is not taking online orders any more. Choose another one.', 'unknown_shop', 404);
    }

    /** Null for a guest. */
    protected function customer(): ?Customer
    {
        return request()->attributes->get('customer');
    }
}
