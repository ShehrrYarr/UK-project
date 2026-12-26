<?php

namespace App\Services;

use App\Enums\AmountType;
use App\Models\MenuItem;
use App\Models\Shop;
use App\Models\TaxRate;
use App\Support\Decimal;
use InvalidArgumentException;

/**
 * Works out net, VAT and gross in whole pence.
 *
 * VAT is rounded once per line and totals are the sum of the lines, so a printed
 * receipt always adds up. An order discount is shared across the lines in
 * proportion to their value, which keeps VAT right when rates are mixed.
 */
class TaxService
{
    /**
     * A line gives a unit price and quantity, or a fixed amount for its share of a meal price.
     *
     * @param  array<int|string, array{unit_price?: string, quantity?: int, amount?: string, tax_rate: string}>  $lines
     * @param  array{type: AmountType, value: string}|null  $discount
     * @param  array<int|string, array{type: AmountType, value: string, tax_rate: string}>  $fees
     * @return array{
     *     subtotal: string, discount: string, fees_total: string, net: string, vat: string, total: string,
     *     lines: array<int|string, array{discount: string, net: string, vat: string, gross: string}>,
     *     fees: array<int|string, array{net: string, vat: string, gross: string}>,
     *     vat_breakdown: array<string, array{net: string, vat: string, gross: string}>,
     * }
     */
    public function calculate(array $lines, bool $pricesIncludeVat, ?array $discount = null, array $fees = []): array
    {
        $amounts = [];
        foreach ($lines as $key => $line) {
            if (isset($line['amount'])) {
                $amounts[$key] = Decimal::toPence($line['amount']);

                continue;
            }
            if ($line['quantity'] < 1) {
                throw new InvalidArgumentException('Line quantity must be at least 1.');
            }
            $amounts[$key] = Decimal::toPence($line['unit_price']) * $line['quantity'];
        }

        $subtotal = array_sum($amounts);
        $discountPence = $discount ? min($subtotal, $this->amount($discount, $subtotal)) : 0;
        $shares = $this->apportion($discountPence, $amounts);
        $feeBase = $subtotal - $discountPence;

        $result = ['lines' => [], 'fees' => []];
        $totals = ['net' => 0, 'vat' => 0, 'gross' => 0];
        $breakdown = [];
        $feesTotal = 0;

        $add = function (array $split, string $rate) use (&$totals, &$breakdown) {
            $rate = Decimal::round($rate, 2);
            foreach ($split as $part => $pence) {
                $totals[$part] += $pence;
                $breakdown[$rate][$part] = ($breakdown[$rate][$part] ?? 0) + $pence;
            }
        };

        foreach ($lines as $key => $line) {
            $split = $this->splitPence($amounts[$key] - $shares[$key], $line['tax_rate'], $pricesIncludeVat);
            $add($split, $line['tax_rate']);
            $result['lines'][$key] = ['discount' => Decimal::fromPence($shares[$key])] + $this->toPounds($split);
        }

        foreach ($fees as $key => $fee) {
            $split = $this->splitPence($this->amount($fee, $feeBase), $fee['tax_rate'], $pricesIncludeVat);
            $add($split, $fee['tax_rate']);
            $feesTotal += $split['gross'];
            $result['fees'][$key] = $this->toPounds($split);
        }

        krsort($breakdown, SORT_NUMERIC);

        return [
            'subtotal' => Decimal::fromPence($subtotal),
            'discount' => Decimal::fromPence($discountPence),
            'fees_total' => Decimal::fromPence($feesTotal),
            'net' => Decimal::fromPence($totals['net']),
            'vat' => Decimal::fromPence($totals['vat']),
            'total' => Decimal::fromPence($totals['gross']),
            'lines' => $result['lines'],
            'fees' => $result['fees'],
            'vat_breakdown' => array_map($this->toPounds(...), $breakdown),
        ];
    }

    /**
     * Shares pence out by weight without losing or inventing a penny: leftovers
     * go to the largest remainders. Also used to split a meal price between its items.
     *
     * @param  array<int|string, int>  $weights
     * @return array<int|string, int>
     */
    public function apportion(int $pence, array $weights): array
    {
        if ($weights === []) {
            return [];
        }
        if ($pence < 0 || min($weights) < 0) {
            throw new InvalidArgumentException('Cannot apportion negative amounts.');
        }

        // Free items only: share equally.
        if (array_sum($weights) === 0) {
            $weights = array_map(fn () => 1, $weights);
        }

        $totalWeight = array_sum($weights);
        $shares = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $shares[$key] = intdiv($pence * $weight, $totalWeight);
            $remainders[$key] = ($pence * $weight) % $totalWeight;
        }

        arsort($remainders);
        $left = $pence - array_sum($shares);
        foreach (array_keys($remainders) as $key) {
            if ($left-- <= 0) {
                break;
            }
            $shares[$key]++;
        }

        return $shares;
    }

    /** The item's own rate, else the shop's default, else the brand's default. */
    public function rateFor(MenuItem $item, Shop $shop): TaxRate
    {
        if ($item->tax_rate_id !== null) {
            return $item->taxRate;
        }

        $default = TaxRate::availableTo($shop)
            ->where('is_default', true)
            ->orderByRaw('shop_id is null')
            ->orderBy('id')
            ->first();

        return $default ?? throw new InvalidArgumentException("Shop [{$shop->name}] has no default VAT rate.");
    }

    /** @param  array{type: AmountType, value: string}  $rule */
    private function amount(array $rule, int $base): int
    {
        if (bccomp($rule['value'], '0', 4) < 0) {
            throw new InvalidArgumentException('Discounts and fees cannot be negative.');
        }

        return $rule['type'] === AmountType::Percent
            ? (int) Decimal::round(bcdiv(bcmul((string) $base, $rule['value'], 10), '100', 10), 0)
            : Decimal::toPence($rule['value']);
    }

    /** @return array{net: int, vat: int, gross: int} */
    private function splitPence(int $amount, string $rate, bool $includesVat): array
    {
        if (bccomp($rate, '0', 2) < 0) {
            throw new InvalidArgumentException('A VAT rate cannot be negative.');
        }

        // Percent to two decimals, as an integer: 20.00 -> 2000.
        $points = (int) Decimal::round(bcmul($rate, '100', 4), 0);
        $divisor = $includesVat ? 10000 + $points : 10000;
        // Integer round-half-up.
        $vat = intdiv(2 * $amount * $points + $divisor, 2 * $divisor);

        return $includesVat
            ? ['net' => $amount - $vat, 'vat' => $vat, 'gross' => $amount]
            : ['net' => $amount, 'vat' => $vat, 'gross' => $amount + $vat];
    }

    /**
     * @param  array{net: int, vat: int, gross: int}  $split
     * @return array{net: string, vat: string, gross: string}
     */
    private function toPounds(array $split): array
    {
        return array_map(Decimal::fromPence(...), $split);
    }
}
