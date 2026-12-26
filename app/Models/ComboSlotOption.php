<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComboSlotOption extends ShopModel
{
    protected function casts(): array
    {
        return [
            'upcharge' => 'decimal:2',
            'is_default' => 'boolean',
        ];
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(ComboSlot::class, 'combo_slot_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
