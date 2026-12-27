<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends ShopModel
{
    protected function casts(): array
    {
        return ['rating' => 'integer', 'is_shown' => 'boolean'];
    }

    /** "Sam Example" is shown as "Sam E." */
    public static function shortName(string $name): string
    {
        $names = preg_split('/\s+/', trim($name));

        return mb_substr($names[0], 0, 50).(count($names) > 1 ? ' '.mb_strtoupper(mb_substr(end($names), 0, 1)).'.' : '');
    }

    public function onlineOrder(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class);
    }
}
