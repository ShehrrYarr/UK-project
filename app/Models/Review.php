<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends ShopModel
{
    protected function casts(): array
    {
        return ['rating' => 'integer', 'is_shown' => 'boolean'];
    }

    public function onlineOrder(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class);
    }
}
