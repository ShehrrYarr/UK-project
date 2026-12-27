<?php

namespace Tests\Unit;

use App\Enums\Allergen;
use Database\Seeders\DemoMenu;
use PHPUnit\Framework\TestCase;

/** Keeps the demo menu connected: suppliers, ingredients, recipes, extras, meals and photos. */
class DemoMenuTest extends TestCase
{
    /** @var array<string, array<int, mixed>> */
    private array $ingredients;

    /** @var array<string, array<int, mixed>> */
    private array $dishes;

    protected function setUp(): void
    {
        $this->ingredients = array_merge(...array_values(DemoMenu::INGREDIENTS));
        $this->dishes = array_merge(...array_values(DemoMenu::ITEMS));
    }

    public function test_ingredients_belong_to_one_known_supplier_and_are_all_used(): void
    {
        $this->assertSame(array_keys(DemoMenu::SUPPLIERS), array_keys(DemoMenu::INGREDIENTS));
        $this->assertCount(array_sum(array_map('count', DemoMenu::INGREDIENTS)), $this->ingredients, 'An ingredient has two suppliers');

        $used = array_merge(...array_map(fn (array $dish) => array_keys($dish[4]), array_values($this->dishes)));
        $this->assertSame([], array_values(array_diff(array_keys($this->ingredients), $used)), 'Bought but in no recipe');
        $this->assertSame([], array_values(array_diff($used, array_keys($this->ingredients))), 'Cooked with but never bought');
        foreach ($this->ingredients as $name => [, $allergens, , $size, , , , , $packs, $each]) {
            foreach ($allergens as $allergen) {
                $this->assertNotNull(Allergen::tryFrom($allergen), "{$name}: {$allergen}");
            }
            $this->assertGreaterThanOrEqual(2 * $each, $size * $packs, "{$name}: the shops are sent more than was bought");
        }
        foreach ([DemoMenu::MIDWEEK, DemoMenu::TOP_UP] as $list) {
            $this->assertSame([], array_diff(array_keys($list), array_keys($this->ingredients)));
        }
    }

    public function test_dishes_have_a_recipe_a_photo_and_a_sensible_margin(): void
    {
        $this->assertGreaterThanOrEqual(50, count($this->dishes));
        $this->assertCount(array_sum(array_map('count', DemoMenu::ITEMS)), $this->dishes, 'Two dishes share a name');
        foreach ($this->dishes as $name => [$eatIn, $takeaway, , , $recipe]) {
            $this->assertNotEmpty($recipe, $name);
            $cost = 0;
            foreach ($recipe as $ingredient => $amount) {
                $cost += $amount * $this->ingredients[$ingredient][4] / $this->ingredients[$ingredient][3];
            }
            $share = $cost / ($takeaway / 1.2);
            $this->assertTrue($share > 0.03 && $share < 0.5, sprintf('%s: ingredients are %d%% of the price', $name, $share * 100));
            $this->assertGreaterThanOrEqual((float) $takeaway, (float) $eatIn, $name);
        }
        foreach (DemoMenu::photos() as $name => $photo) {
            $this->assertFileExists(dirname(__DIR__, 2)."/public/assets/images/store/{$photo}.jpg", $name);
        }
        $this->assertSame([], array_diff([...DemoMenu::LIKED, ...DemoMenu::FEATURED], array_keys(DemoMenu::photos())));
    }

    public function test_extras_and_meals_fit_the_dishes_they_are_on(): void
    {
        foreach ($this->dishes as $name => [, , , , $recipe, $groups]) {
            foreach ($groups as $key) {
                foreach (DemoMenu::GROUPS[$key][3] as [$label, , $action, $ingredient]) {
                    $this->assertArrayHasKey($ingredient, $this->ingredients, $label);
                    if ($action === 'remove') {
                        $this->assertArrayHasKey($ingredient, $recipe, "{$name} offers \"{$label}\"");
                    }
                }
            }
        }
        foreach (DemoMenu::MEALS as $meal => [, $price, , , $slots]) {
            $separately = 0;
            foreach ($slots as $label => [$quantity, $options]) {
                $this->assertSame([], array_diff(array_keys($options), array_keys($this->dishes)), "{$meal}: {$label}");
                $this->assertSame('0', reset($options), "{$meal}: the first choice costs nothing extra");
                $separately += $quantity * $this->dishes[array_key_first($options)][1];
            }
            $this->assertLessThan($separately, (float) $price, "{$meal} costs more than its parts");
        }
    }
}
