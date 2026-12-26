<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;

abstract class ShopModel extends TenantModel
{
    use BelongsToShop;
}
