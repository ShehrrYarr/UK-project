<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a TV in the shop shows. Usually one TV is connected to it, but several may show the same. */
class TvScreen extends ShopModel
{
    public const MAX = 12;

    /** How the TV hangs, as degrees to turn the picture. */
    public const TURNS = [0 => 'Lying wide', 90 => 'Upright, turned to the right', 270 => 'Upright, turned to the left'];

    protected function casts(): array
    {
        return ['turn' => 'integer', 'seconds' => 'integer', 'playlist' => 'array'];
    }

    /** @return HasMany<Device, $this> the TVs that show this now */
    public function tvs(): HasMany
    {
        return $this->hasMany(Device::class)->whereNull('revoked_at')->orderBy('id');
    }

    public function isUpright(): bool
    {
        return $this->turn !== 0;
    }

    /** Signs its TVs out, which then ask for a new code. */
    public function disconnect(): void
    {
        $this->tvs()->update(['revoked_at' => now()]);
    }
}
