<?php

namespace Tests\Unit;

use App\Enums\Unit;
use App\Support\Decimal;
use App\Support\UnitConverter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DecimalAndUnitTest extends TestCase
{
    public function test_rounding_and_money(): void
    {
        $this->assertSame('1.01', Decimal::round('1.005', 2));
        $this->assertSame('-1.01', Decimal::round('-1.005', 2));
        $this->assertSame('0.00', Decimal::round('-0.001', 2));
        $this->assertSame(1250, Decimal::toPence('12.50'));
        $this->assertSame('0.05', Decimal::fromPence(5));
        $this->assertSame('£1,234.50', Decimal::gbp('1234.5'));
        $this->assertSame('-£0.05', Decimal::gbp('-0.05'));
    }

    public static function conversions(): array
    {
        return [
            ['1.5', Unit::Kilogram, Unit::Gram, '1500.0000'],
            ['150', Unit::Gram, Unit::Kilogram, '0.1500'],
            ['15', Unit::Millilitre, Unit::Litre, '0.0150'],
            ['3', Unit::Piece, Unit::Piece, '3.0000'],
        ];
    }

    #[DataProvider('conversions')]
    public function test_converts_units(string $quantity, Unit $from, Unit $to, string $expected): void
    {
        $this->assertSame($expected, UnitConverter::convert($quantity, $from, $to));
    }

    public function test_rejects_weight_to_volume(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UnitConverter::convert('1', Unit::Gram, Unit::Millilitre);
    }

    public function test_rejects_a_conversion_that_would_lose_precision(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UnitConverter::convert('0.01', Unit::Gram, Unit::Kilogram);
    }
}
