<?php

namespace App\Support;

use App\Enums\Unit;
use InvalidArgumentException;

/** Converts within weight (g, kg) or volume (ml, L). Pieces convert only to pieces. */
final class UnitConverter
{
    /** Decimal places of every stock quantity column. */
    public const SCALE = 4;

    public static function convert(string|int $quantity, Unit $from, Unit $to): string
    {
        [$fromKind, $fromFactor] = self::definition($from);
        [$toKind, $toFactor] = self::definition($to);

        if ($fromKind !== $toKind) {
            throw new InvalidArgumentException("Cannot convert {$from->value} to {$to->value}.");
        }

        $exact = bcdiv(bcmul((string) $quantity, $fromFactor, 10), $toFactor, 10);
        $result = Decimal::round($exact, self::SCALE);

        if (bccomp($result, $exact, 10) !== 0) {
            throw new InvalidArgumentException("{$quantity} {$from->value} is too precise to store in {$to->value}. Use a smaller unit for this ingredient.");
        }

        return $result;
    }

    public static function compatible(Unit $a, Unit $b): bool
    {
        return self::definition($a)[0] === self::definition($b)[0];
    }

    /** @return array{string, string} kind and size in the smallest unit of that kind */
    private static function definition(Unit $unit): array
    {
        return match ($unit) {
            Unit::Gram => ['weight', '1'],
            Unit::Kilogram => ['weight', '1000'],
            Unit::Millilitre => ['volume', '1'],
            Unit::Litre => ['volume', '1000'],
            Unit::Piece => ['count', '1'],
        };
    }
}
