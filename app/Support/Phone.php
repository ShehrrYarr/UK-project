<?php

namespace App\Support;

final class Phone
{
    /** "07700 900123" becomes "+447700900123". Null when it cannot be a phone number. */
    public static function international(?string $value): ?string
    {
        $value = preg_replace('/\(0\)|[^+0-9]/', '', (string) $value);
        $value = match (true) {
            str_starts_with($value, '+') => $value,
            str_starts_with($value, '00') => '+'.substr($value, 2),
            str_starts_with($value, '0') => '+44'.substr($value, 1),
            default => $value,
        };

        return preg_match('/^\+[1-9]\d{8,14}$/', $value) === 1 ? $value : null;
    }

    /** Only mobiles can receive a text. Numbers from other countries are given the benefit of the doubt. */
    public static function mobile(?string $value): ?string
    {
        $value = self::international($value);

        return $value !== null && (! str_starts_with($value, '+44') || str_starts_with($value, '+447')) ? $value : null;
    }
}
