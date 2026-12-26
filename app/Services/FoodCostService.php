<?php

namespace App\Services;

use App\Models\ComboSlot;
use App\Models\MenuItem;
use App\Support\Decimal;

/** Estimated ingredient cost and gross margin, both excluding VAT. */
class FoodCostService
{
    /** Load recipes.ingredient first, and for combos comboSlots.options.menuItem.recipes.ingredient. */
    public function cost(MenuItem $item): string
    {
        if (! $item->isCombo()) {
            return $item->foodCost();
        }

        // A meal's cost depends on what is picked, so this uses each slot's default choice.
        return $item->comboSlots->reduce(function (string $sum, ComboSlot $slot) {
            $choice = $slot->options->firstWhere('is_default', true) ?? $slot->options->first();

            return $choice?->menuItem ? bcadd($sum, bcmul($choice->menuItem->foodCost(), (string) $slot->quantity, 10), 10) : $sum;
        }, '0');
    }

    /** @return array{net: string, profit: string, percent: ?string} percent is null when the item is free */
    public function margin(string $price, string $rate, bool $includesVat, string $cost): array
    {
        $net = $includesVat ? bcdiv(bcmul($price, '100', 10), bcadd('100', $rate, 4), 10) : $price;
        $profit = bcsub($net, $cost, 10);

        return [
            'net' => Decimal::round($net, 2),
            'profit' => Decimal::round($profit, 2),
            'percent' => bccomp($net, '0', 4) > 0 ? Decimal::round(bcdiv(bcmul($profit, '100', 10), $net, 10), 1) : null,
        ];
    }
}
