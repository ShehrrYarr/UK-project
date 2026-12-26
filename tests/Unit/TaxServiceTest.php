<?php

namespace Tests\Unit;

use App\Enums\AmountType;
use App\Services\TaxService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TaxServiceTest extends TestCase
{
    private function line(string $price, int $quantity = 1, string $rate = '20.00'): array
    {
        return ['unit_price' => $price, 'quantity' => $quantity, 'tax_rate' => $rate];
    }

    public function test_vat_is_taken_out_of_inclusive_prices(): void
    {
        $r = (new TaxService)->calculate([$this->line('12.00')], true);
        $this->assertSame(['10.00', '2.00', '12.00'], [$r['net'], $r['vat'], $r['total']]);
    }

    public function test_vat_is_added_to_exclusive_prices(): void
    {
        $r = (new TaxService)->calculate([$this->line('12.00')], false);
        $this->assertSame(['12.00', '2.40', '14.40'], [$r['net'], $r['vat'], $r['total']]);
    }

    public function test_half_pennies_round_up(): void
    {
        // 20% of 12p = 2.4p -> 2p; 5% of 10p = 0.5p -> 1p
        $r = (new TaxService)->calculate([$this->line('0.12'), $this->line('0.10', 1, '5')], false);
        $this->assertSame('0.02', $r['lines'][0]['vat']);
        $this->assertSame('0.01', $r['lines'][1]['vat']);
    }

    public function test_discount_is_shared_across_mixed_rates(): void
    {
        $r = (new TaxService)->calculate(
            [$this->line('12.00'), $this->line('4.00', 1, '0')], true, ['type' => AmountType::Percent, 'value' => '10'],
        );
        $this->assertSame('1.60', $r['discount']);
        $this->assertSame(['1.20', '0.40'], array_column($r['lines'], 'discount'));
        // 10.80 gross at 20% -> 1.80 VAT; the zero-rated line carries none.
        $this->assertSame(['12.60', '1.80', '14.40'], [$r['net'], $r['vat'], $r['total']]);
        $this->assertSame(['net' => '3.60', 'vat' => '0.00', 'gross' => '3.60'], $r['vat_breakdown']['0.00']);
    }

    public function test_fixed_discount_never_exceeds_the_order(): void
    {
        $r = (new TaxService)->calculate([$this->line('3.00')], true, ['type' => AmountType::Fixed, 'value' => '5.00']);
        $this->assertSame(['3.00', '0.00'], [$r['discount'], $r['total']]);
    }

    public function test_percentage_fee_applies_after_the_discount_with_its_own_vat(): void
    {
        $r = (new TaxService)->calculate(
            [$this->line('20.00')], true,
            ['type' => AmountType::Fixed, 'value' => '8.00'],
            ['service' => ['type' => AmountType::Percent, 'value' => '10', 'tax_rate' => '20']],
        );
        $this->assertSame(['net' => '1.00', 'vat' => '0.20', 'gross' => '1.20'], $r['fees']['service']);
        $this->assertSame(['1.20', '13.20', '2.20'], [$r['fees_total'], $r['total'], $r['vat']]);
    }

    public function test_apportioning_never_loses_a_penny(): void
    {
        $tax = new TaxService;
        $this->assertSame(100, array_sum($tax->apportion(100, ['a' => 1, 'b' => 1, 'c' => 1])));
        $this->assertSame([34, 33, 33], $tax->apportion(100, [1, 1, 1]));
        $this->assertSame([5, 5], $tax->apportion(10, [0, 0]));
        $this->assertSame([], $tax->apportion(0, []));
    }

    public function test_random_orders_always_add_up(): void
    {
        mt_srand(42);
        $tax = new TaxService;
        for ($i = 0; $i < 2000; $i++) {
            $lines = [];
            for ($n = mt_rand(1, 6); $n > 0; $n--) {
                $lines[] = $this->line(sprintf('%d.%02d', mt_rand(0, 30), mt_rand(0, 99)), mt_rand(1, 5), ['0', '5', '20', '12.50'][mt_rand(0, 3)]);
            }
            $inclusive = (bool) mt_rand(0, 1);
            $r = $tax->calculate($lines, $inclusive, ['type' => AmountType::Percent, 'value' => (string) mt_rand(0, 100)],
                [['type' => AmountType::Percent, 'value' => '12.5', 'tax_rate' => '20']]);

            $this->assertSame($r['total'], bcadd($r['net'], $r['vat'], 2));
            $sum = fn (array $rows, string $key) => array_reduce(array_column($rows, $key), fn ($c, $v) => bcadd($c, $v, 2), '0.00');
            $this->assertSame($r['total'], bcadd($sum($r['lines'], 'gross'), $sum($r['fees'], 'gross'), 2));
            $this->assertSame($r['total'], $sum($r['vat_breakdown'], 'gross'));
            $this->assertSame($r['discount'], $sum($r['lines'], 'discount'));
            if ($inclusive) {
                $this->assertSame($r['total'], bcadd(bcsub($r['subtotal'], $r['discount'], 2), $r['fees_total'], 2));
            }
        }
    }

    public function test_rejects_negative_discounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TaxService)->calculate([$this->line('3.00')], true, ['type' => AmountType::Fixed, 'value' => '-1']);
    }
}
