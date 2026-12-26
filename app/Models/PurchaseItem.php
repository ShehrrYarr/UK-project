<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends TenantModel
{
    protected function casts(): array
    {
        return [
            'pack_quantity' => 'decimal:4',
            'units_per_pack' => 'decimal:4',
            'pack_cost' => 'decimal:4',
            'quantity' => 'decimal:4',
            'unit_cost' => 'decimal:6',
            'vat_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'expiry_date' => 'date',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
