<?php

namespace App\Support;

/** Exact decimal arithmetic on strings; money and stock never pass through floats. */
final class Decimal
{
    /** Rounds half away from zero. */
    public static function round(string|int $value, int $scale): string
    {
        $value = (string) $value;
        $half = '0.'.str_repeat('0', $scale).'5';
        $rounded = bccomp($value, '0', 20) < 0
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);

        return bccomp($rounded, '0', $scale) === 0 ? bcadd('0', '0', $scale) : $rounded;
    }

    public static function toPence(string|int $pounds): int
    {
        return (int) self::round(bcmul((string) $pounds, '100', 10), 0);
    }

    public static function fromPence(int $pence): string
    {
        return bcdiv((string) $pence, '100', 2);
    }

    /** "£1,234.50" */
    public static function gbp(string|int $pounds): string
    {
        $pence = self::toPence($pounds);
        $absolute = abs($pence);

        return ($pence < 0 ? '-' : '').'£'.number_format(intdiv($absolute, 100)).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
