<?php

namespace Tests\Unit;

use App\Exceptions\PosException;
use App\Services\OrderPricer;
use App\Services\TaxService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** The till (JavaScript) and the server (PHP) must agree to the penny on every order. */
class PricingParityTest extends TestCase
{
    public function test_random_orders_price_the_same_in_php_and_javascript(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node is not installed.');
        }

        mt_srand(20261227);
        $priced = 0;
        for ($batch = 0; $batch < 6; $batch++) {
            $priced += $this->compareBatch($node, 500);
        }
        $this->assertGreaterThan(1500, $priced);
    }

    private function compareBatch(string $node, int $size): int
    {
        $pricer = new OrderPricer(new TaxService);
        $cases = $expected = [];
        $priced = 0;
        for ($i = 0; $i < $size; $i++) {
            $catalog = $this->catalog();
            $cart = $this->cart($catalog);
            $cases[] = [$catalog, $cart];
            try {
                $result = $pricer->price($catalog, $cart);
                $priced++;
                $this->assertSame($result['total'], $result['net'] + $result['vat']);
                $this->assertSame($result['total'], array_sum(array_column($result['vat_lines'], 'gross')));
                $this->assertSame($result['total'], array_sum(array_column($result['lines'], 'gross')) + $result['fees_total']);
                foreach ($result['lines'] as $line) {
                    if ($line['components']) {
                        $this->assertSame($line['amount'], array_sum(array_column($line['components'], 'amount')));
                    }
                }
                $expected[] = $result;
            } catch (PosException $e) {
                $expected[] = ['error' => $e->getMessage(), 'reason' => $e->reason];
            }
        }
        $script = <<<'JS'
        const { price } = require(process.argv[1]);
        let input = '';
        process.stdin.on('data', (c) => { input += c; }).on('end', () => {
          process.stdout.write(JSON.stringify(JSON.parse(input).map(([catalog, cart]) => {
            try { return price(catalog, cart); } catch (e) { return { error: e.message, reason: e.reason }; }
          })));
        });
        JS;
        $process = new Process([$node, '-e', $script, realpath(__DIR__.'/../../public/assets/js/usfms/pricing.js')]);
        $process->setInput(json_encode($cases))->mustRun();
        $actual = json_decode($process->getOutput(), true);

        foreach ($expected as $i => $result) {
            $this->assertEqualsCanonicalizing(array_keys($result), array_keys($actual[$i]));
            $this->assertEquals($this->sorted($result), $this->sorted($actual[$i]), "Order {$i} differs.");
        }

        return $priced;
    }

    private function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($entry) => is_array($entry) ? $this->sorted($entry) : $entry, $value);
    }

    private function catalog(): array
    {
        $rates = [0, 500, 1250, 2000];
        $groups = [];
        foreach ([1, 2] as $id) {
            $min = mt_rand(0, 1);
            $groups[] = ['id' => $id, 'name' => "Group {$id}", 'min' => $min, 'max' => mt_rand(0, 1) ? $min + 1 : null, 'modifiers' => array_map(fn ($n) => [
                'id' => $id * 10 + $n, 'name' => "Mod {$id}{$n}", 'price' => mt_rand(0, 3) * 35, 'action' => 'add', 'ingredient_id' => null, 'ingredient_qty' => null,
                'allergens' => mt_rand(0, 1) ? ['Milk'] : [],
            ], [1, 2, 3])];
        }
        $items = [];
        for ($id = 1; $id <= 5; $id++) {
            $items[] = ['id' => $id, 'type' => 'item', 'name' => "Item {$id}", 'eat_in' => mt_rand(0, 1500), 'takeaway' => mt_rand(0, 1500),
                'rate' => $rates[array_rand($rates)], 'tax_name' => 'VAT', 'allergens' => mt_rand(0, 1) ? ['Milk', 'Eggs'] : [], 'groups' => mt_rand(0, 1) ? [1, 2] : [], 'slots' => []];
        }
        $items[] = ['id' => 9, 'type' => 'combo', 'name' => 'Meal', 'eat_in' => mt_rand(100, 2000), 'takeaway' => mt_rand(100, 2000), 'rate' => 2000, 'tax_name' => 'VAT',
            'allergens' => [], 'groups' => [], 'slots' => array_map(fn ($slot) => ['id' => $slot, 'name' => "Slot {$slot}", 'quantity' => mt_rand(1, 3),
                'options' => array_map(fn ($id) => ['item_id' => $id, 'upcharge' => mt_rand(0, 2) * 75, 'default' => false], [1, 2, 3, 4, 5])], [1, 2, 3])];
        $rule = fn (int $id) => mt_rand(0, 1) ? ['id' => $id, 'name' => "Rule {$id}", 'type' => 'percent', 'value' => mt_rand(1, 10000)]
            : ['id' => $id, 'name' => "Rule {$id}", 'type' => 'fixed', 'value' => mt_rand(1, 900)];

        return [
            'prices_include_vat' => (bool) mt_rand(0, 1), 'items' => $items, 'groups' => $groups, 'discounts' => [$rule(1), $rule(2)],
            'fees' => array_map(fn ($id) => $rule($id) + ['applies_to' => ['both', 'eat_in', 'takeaway'][mt_rand(0, 2)], 'automatic' => (bool) mt_rand(0, 1), 'rate' => $rates[array_rand($rates)]], [1, 2]),
        ];
    }

    private function cart(array $catalog): array
    {
        $modifiers = fn (int $itemId) => $catalog['items'][$itemId - 1]['groups'] === [] ? [] : (mt_rand(0, 5) ? [11, 22] : [mt_rand(11, 13), mt_rand(21, 24), 12]);
        $rows = [];
        for ($i = mt_rand(1, 5); $i > 0; $i--) {
            if (mt_rand(0, 2) === 0) {
                $rows[] = ['item_id' => 9, 'quantity' => mt_rand(1, 4), 'notes' => 'No salt', 'choices' => array_map(function ($slot) use ($modifiers) {
                    $id = mt_rand(1, 5);

                    return ['slot_id' => $slot, 'item_id' => $id, 'modifiers' => $modifiers($id)];
                }, mt_rand(0, 20) ? [1, 2, 3] : [1, 2])];
            } else {
                $id = mt_rand(1, 5);
                $rows[] = ['item_id' => mt_rand(0, 60) ? $id : 77, 'quantity' => mt_rand(1, 6), 'modifiers' => $modifiers($id), 'notes' => null];
            }
        }

        return ['order_type' => mt_rand(0, 1) ? 'eat_in' : 'takeaway', 'items' => $rows, 'discount_id' => [null, 1, 2, 2][mt_rand(0, 3)], 'fee_ids' => mt_rand(0, 1) ? [1, 2] : []];
    }
}
