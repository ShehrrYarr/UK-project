<?php

namespace App\Models;

use App\Models\Concerns\OptionallyBelongsToShop;

class TaxRate extends TenantModel
{
    use OptionallyBelongsToShop;

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
