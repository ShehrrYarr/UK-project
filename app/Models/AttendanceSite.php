<?php

namespace App\Models;

use Illuminate\Support\Str;

/** Where a branch is, and the code that its QR code and NFC stickers hold. */
class AttendanceSite extends ShopModel
{
    protected $attributes = ['radius' => 150, 'late_after' => 5];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'radius' => 'integer', 'late_after' => 'integer'];
    }

    /** @return array<string, string> */
    public static function rules(string $prefix = ''): array
    {
        return ["{$prefix}latitude" => 'required|numeric|between:-90,90', "{$prefix}longitude" => 'required|numeric|between:-180,180', "{$prefix}radius" => 'required|integer|between:50,1000', "{$prefix}late_after" => 'required|integer|between:0,60'];
    }

    /** Every branch gets one the first time it is needed. */
    public static function of(Shop $shop): self
    {
        $site = self::firstWhere('shop_id', $shop->id) ?? self::createOrFirst(['shop_id' => $shop->id], ['code' => self::newCode()]);

        return $site->setRelation('shop', $shop);
    }

    public static function newCode(): string
    {
        return Str::random(32);
    }

    /** @return array{float, float}|null */
    public function position(): ?array
    {
        if ($this->latitude !== null && $this->longitude !== null) {
            return [$this->latitude, $this->longitude];
        }

        return $this->shop->latitude !== null && $this->shop->longitude !== null ? [$this->shop->latitude, $this->shop->longitude] : null;
    }

    /** Nobody set the position on the spot, so it is only as good as the postcode. */
    public function isFromAddress(): bool
    {
        return $this->latitude === null || $this->longitude === null;
    }

    public function url(): string
    {
        return route('team.code', ['code' => $this->code]);
    }
}
