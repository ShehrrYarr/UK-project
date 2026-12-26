<?php

namespace App\Services;

use App\Exceptions\PosException;
use App\Support\Decimal;

/**
 * Prices a basket against a menu catalogue. public/assets/js/usfms/pricing.js is the same
 * calculation for the till, and PricingParityTest keeps the two identical.
 */
class OrderPricer
{
    public function __construct(private TaxService $taxes) {}

    /**
     * @param  array<string, mixed>  $catalog  from MenuCatalog
     * @param  array<string, mixed>  $cart  {order_type, items: [{item_id, quantity, modifiers: [id], notes, choices: [{slot_id, item_id, modifiers: [id]}]}], discount_id, fee_ids}
     * @return array<string, mixed> money in pence
     */
    public function price(array $catalog, array $cart): array
    {
        $items = array_column($catalog['items'], null, 'id');
        $groups = array_column($catalog['groups'], null, 'id');
        $type = $cart['order_type'];

        $lines = [];
        $taxable = [];
        foreach (array_values($cart['items']) as $index => $row) {
            $item = $items[$row['item_id']] ?? throw $this->unavailable();
            $lines[$index] = $item['type'] === 'combo'
                ? $this->meal($item, $row, $type, $items, $groups)
                : $this->single($item, $row, $type, $groups);

            foreach ($lines[$index]['components'] ?: [$lines[$index]] as $part => $line) {
                $taxable["{$index}.{$part}"] = ['amount' => Decimal::fromPence($line['amount']), 'tax_rate' => Decimal::fromPence($line['rate'])];
            }
        }

        $discount = null;
        if ($cart['discount_id'] ?? null) {
            $discount = array_column($catalog['discounts'], null, 'id')[$cart['discount_id']] ?? throw $this->unavailable('That discount is no longer available.');
        }

        $fees = array_values(array_filter($catalog['fees'], fn (array $fee) => in_array($fee['applies_to'], ['both', $type], true)
            && ($fee['automatic'] || in_array($fee['id'], $cart['fee_ids'] ?? [], true))));

        $totals = $this->taxes->calculate(
            $taxable,
            $catalog['prices_include_vat'],
            $discount ? MenuCatalog::rule($discount) : null,
            array_map(fn (array $fee) => MenuCatalog::rule($fee) + ['tax_rate' => Decimal::fromPence($fee['rate'])], $fees),
        );

        foreach ($lines as $index => $line) {
            foreach ($line['components'] as $part => $component) {
                $lines[$index]['components'][$part] = $component + $this->pence($totals['lines']["{$index}.{$part}"]);
            }
            $lines[$index] += $line['components'] === []
                ? $this->pence($totals['lines']["{$index}.0"])
                : $this->sum($lines[$index]['components'], ['discount', 'net', 'vat', 'gross']);
        }

        return [
            'lines' => $lines,
            'discount_id' => $discount['id'] ?? null,
            'discount_name' => $discount['name'] ?? null,
            'fees' => array_map(fn (array $fee, array $split) => ['id' => $fee['id'], 'name' => $fee['name'], 'rate' => $fee['rate']] + $this->pence($split), $fees, $totals['fees']),
            'subtotal' => Decimal::toPence($totals['subtotal']),
            'discount' => Decimal::toPence($totals['discount']),
            'fees_total' => Decimal::toPence($totals['fees_total']),
            'net' => Decimal::toPence($totals['net']),
            'vat' => Decimal::toPence($totals['vat']),
            'total' => Decimal::toPence($totals['total']),
            'vat_lines' => array_map(fn (string|int $rate, array $split) => ['rate' => Decimal::toPence($rate)] + $this->pence($split),
                array_keys($totals['vat_breakdown']), array_values($totals['vat_breakdown'])),
        ];
    }

    /** @return array<string, mixed> */
    private function single(array $item, array $row, string $type, array $groups): array
    {
        $modifiers = $this->modifiers($item, $row['modifiers'] ?? [], $groups);
        $unit = $item[$type] + array_sum(array_column($modifiers, 'price'));

        return $this->line($item, 'item', $row['quantity'], $unit, $unit * $row['quantity'], $modifiers, $row['notes'] ?? null);
    }

    /**
     * The meal price is shared between the chosen items by their normal price, so VAT is
     * right when rates differ. Extra charges stay with the item they belong to.
     *
     * @return array<string, mixed>
     */
    private function meal(array $meal, array $row, string $type, array $items, array $groups): array
    {
        $choices = array_column($row['choices'] ?? [], null, 'slot_id');
        $weights = $extras = $parts = [];

        foreach ($meal['slots'] as $i => $slot) {
            $choice = $choices[$slot['id']] ?? throw new PosException("Choose \"{$slot['name']}\" for {$meal['name']}.");
            $option = array_column($slot['options'], null, 'item_id')[$choice['item_id']] ?? throw $this->unavailable();
            $item = $items[$choice['item_id']] ?? throw $this->unavailable();
            $modifiers = $this->modifiers($item, $choice['modifiers'] ?? [], $groups);

            $weights[$i] = $item[$type] * $slot['quantity'];
            $extras[$i] = $option['upcharge'] + array_sum(array_column($modifiers, 'price')) * $slot['quantity'];
            $parts[$i] = [$item, $slot['quantity'], $modifiers];
        }
        if ($parts === []) {
            throw $this->unavailable();
        }

        $shares = $this->taxes->apportion($meal[$type], $weights);
        $components = [];
        foreach ($parts as $i => [$item, $perMeal, $modifiers]) {
            $quantity = $perMeal * $row['quantity'];
            $amount = ($shares[$i] + $extras[$i]) * $row['quantity'];
            $components[] = $this->line($item, 'component', $quantity, intdiv(2 * $amount + $quantity, 2 * $quantity), $amount, $modifiers, null);
        }

        $unit = $meal[$type] + array_sum($extras);
        $line = $this->line($meal, 'combo', $row['quantity'], $unit, $unit * $row['quantity'], [], $row['notes'] ?? null);
        $line['rate'] = null;
        $line['tax_name'] = null;
        $line['allergens'] = [];
        $line['components'] = $components;

        return $line;
    }

    /** @return array<string, mixed> */
    private function line(array $item, string $type, int $quantity, int $unit, int $amount, array $modifiers, ?string $notes): array
    {
        return [
            'type' => $type,
            'item_id' => $item['id'],
            'name' => $item['name'],
            'quantity' => $quantity,
            'unit_price' => $unit,
            'amount' => $amount,
            'rate' => $item['rate'],
            'tax_name' => $item['tax_name'],
            'modifiers' => $modifiers,
            'allergens' => array_values(array_unique(array_merge($item['allergens'], ...array_column($modifiers, 'allergens')))),
            'notes' => $notes ?: null,
            'components' => [],
        ];
    }

    /**
     * Checks the choices against each group's rules and returns them in menu order.
     *
     * @param  list<int>  $chosen
     * @return list<array<string, mixed>>
     */
    private function modifiers(array $item, array $chosen, array $groups): array
    {
        $chosen = array_values(array_unique($chosen));
        $picked = [];
        foreach ($item['groups'] as $groupId) {
            $group = $groups[$groupId] ?? null;
            if (! $group) {
                continue;
            }
            $mine = array_values(array_filter($group['modifiers'], fn (array $modifier) => in_array($modifier['id'], $chosen, true)));
            if (count($mine) < $group['min']) {
                throw new PosException("Choose at least {$group['min']} from \"{$group['name']}\" for {$item['name']}.");
            }
            if ($group['max'] !== null && count($mine) > $group['max']) {
                throw new PosException("Choose no more than {$group['max']} from \"{$group['name']}\" for {$item['name']}.");
            }
            array_push($picked, ...$mine);
        }
        if (count($picked) !== count($chosen)) {
            throw $this->unavailable();
        }

        return $picked;
    }

    /** @return array<string, int> */
    private function pence(array $split): array
    {
        return array_map(Decimal::toPence(...), $split);
    }

    /** @return array<string, int> */
    private function sum(array $rows, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key) => array_sum(array_column($rows, $key)), $keys));
    }

    private function unavailable(string $message = 'Something in this order is no longer on the menu.'): PosException
    {
        return new PosException($message, 'unavailable');
    }
}
