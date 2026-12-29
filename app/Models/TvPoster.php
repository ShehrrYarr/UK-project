<?php

namespace App\Models;

/** A shop's own picture for between the menu pages. */
class TvPoster extends ShopModel
{
    public const MAX = 20;

    protected function casts(): array
    {
        return ['seconds' => 'integer'];
    }
}
