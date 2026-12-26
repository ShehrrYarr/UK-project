<?php

namespace App\Models;

use App\Enums\AmountType;
use App\Enums\OrderType;
use App\Models\Concerns\OptionallyBelongsToShop;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceFee extends TenantModel
{
    use OptionallyBelongsToShop;

    protected function casts(): array
    {
        return [
            'type' => AmountType::class,
            'value' => 'decimal:2',
            'is_automatic' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function appliesTo(OrderType $orderType): bool
    {
        return in_array($this->applies_to, ['both', $orderType->value], true);
    }
}
