<?php

namespace App\Support;

final class Postcode
{
    public const PATTERN = '/^[A-Z]{1,2}\d[A-Z\d]? \d[A-Z]{2}$/';

    /** "nw18ab" becomes "NW1 8AB". Null when it is not shaped like a full UK postcode. */
    public static function normalise(?string $value): ?string
    {
        $value = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
        $value = strlen($value) > 3 ? substr($value, 0, -3).' '.substr($value, -3) : $value;

        return preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }

    /** An area a shop can list: "NW1", or "NW1 8" for one sector. */
    public static function normaliseArea(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/', ' ', strtoupper((string) $value)));

        return preg_match('/^[A-Z]{1,2}\d[A-Z\d]?( \d)?$/', $value) === 1 ? $value : null;
    }

    /** NW1 covers NW1 8AB but not NW10 1AA. */
    public static function isWithin(string $postcode, string $area): bool
    {
        return str_contains($area, ' ') ? str_starts_with($postcode, $area) : strstr($postcode, ' ', true) === $area;
    }
}
