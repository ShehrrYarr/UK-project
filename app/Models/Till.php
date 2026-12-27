<?php

namespace App\Models;

use App\Exceptions\PosException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Till extends ShopModel
{
    protected static function booted(): void
    {
        // Unlinking a till, or handing it to another device, also signs the app on the old device out.
        static::updated(function (Till $till) {
            if ($till->wasChanged('device_id') && $previous = $till->getOriginal('device_id')) {
                Device::revoke($previous);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /** Makes a browser or tablet the only one that uses this till. Call it with the shop set. */
    public static function link(int $id, string $deviceId, bool $takeOver = false): self
    {
        return DB::transaction(function () use ($id, $deviceId, $takeOver) {
            $till = self::where('is_active', true)->lockForUpdate()->findOrFail($id);
            if ($till->device_id !== null && $till->device_id !== $deviceId && ! $takeOver) {
                throw new PosException('This till is linked to another device. A Shop Admin can unlink it in Tills and settings.', 'till_taken', 409);
            }
            self::where('device_id', $deviceId)->whereKeyNot($till->id)->update(['device_id' => null]);
            $till->update(['device_id' => $deviceId]);

            return $till;
        });
    }
}
