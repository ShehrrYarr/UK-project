<?php

namespace App\Support;

final class Distance
{
    /** Miles in a straight line. */
    public static function miles(float $latA, float $lngA, float $latB, float $lngB): float
    {
        [$a, $b, $lat, $lng] = array_map(deg2rad(...), [$latA, $latB, $latB - $latA, $lngB - $lngA]);
        $h = sin($lat / 2) ** 2 + cos($a) * cos($b) * sin($lng / 2) ** 2;

        return 3958.8 * 2 * asin(min(1, sqrt($h)));
    }
}
