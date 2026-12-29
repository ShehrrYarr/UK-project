<?php

namespace App\Services;

use App\Exceptions\PosException;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Shop;
use App\Models\ShopStock;
use App\Support\Decimal;
use Closure;
use Illuminate\Support\Collection;

/**
 * The shop's menu as customers see it: online prices, no hidden items, only automatic fees.
 * Prices always include VAT here, even when the shop's till adds it on top, because prices
 * shown to consumers in the UK must include it.
 */
class OnlineMenu
{
    public function __construct(private MenuCatalog $menus) {}

    /** @return array{hash: string, data: array<string, mixed>} data has the shape OrderPricer expects */
    public function current(Shop $shop): array
    {
        return $this->adapted($shop, 'is_online', fn (array $item, MenuItem $settings) => [
            'takeaway' => $settings->price_online === null ? $item['takeaway'] : Decimal::toPence($settings->price_online),
        ]);
    }

    /**
     * The till's menu made ready for customers.
     *
     * @param  string  $switch  the column that says whether a dish is on this menu
     * @param  Closure(array<string, mixed>, MenuItem): array<string, int>  $prices  the menu prices by order type
     * @return array{hash: string, data: array<string, mixed>}
     */
    protected function adapted(Shop $shop, string $switch, Closure $prices): array
    {
        $catalog = $this->menus->build($shop);
        $online = MenuItem::where('shop_id', $shop->id)->get(['id', $switch, 'liked_rank', 'featured_rank', 'price_online'])->keyBy('id');
        $addVat = fn (int $pence, int $rate) => $catalog['prices_include_vat'] ? $pence : $pence + intdiv(2 * $pence * $rate + 10000, 20000);
        $default = max([0, ...array_column($catalog['items'], 'rate')]);

        foreach ($catalog['items'] as $i => $item) {
            $settings = $online[$item['id']];
            $catalog['items'][$i] = array_map(fn (int $price) => $addVat($price, $item['type'] === 'combo' ? $default : $item['rate']), $prices($item, $settings)) + [
                // Still needed when it is a choice in a meal, so it is marked rather than removed.
                'hidden' => ! $settings->{$switch},
                'liked' => $settings->liked_rank,
                'featured' => $settings->featured_rank,
                'slots' => array_map(fn (array $slot) => ['options' => array_map(fn (array $option) => ['upcharge' => $addVat($option['upcharge'], $default)] + $option, $slot['options'])] + $slot, $item['slots']),
            ] + array_diff_key($item, ['eat_in' => 1, 'takeaway' => 1]);
        }
        foreach ($catalog['groups'] as $g => $group) {
            foreach ($group['modifiers'] as $m => $modifier) {
                $catalog['groups'][$g]['modifiers'][$m]['price'] = $addVat($modifier['price'], $default);
            }
        }
        $types = $catalog['items'] === [] ? [] : ['both', ...array_intersect(['eat_in', 'takeaway'], array_keys($catalog['items'][0]))];
        $catalog['fees'] = array_values(array_filter($catalog['fees'], fn (array $fee) => $fee['automatic'] && in_array($fee['applies_to'], $types, true)));
        foreach ($catalog['fees'] as $i => $fee) {
            $catalog['fees'][$i]['value'] = $fee['type'] === 'fixed' ? $addVat($fee['value'], $fee['rate']) : $fee['value'];
        }
        $catalog['discounts'] = [];
        $catalog['prices_include_vat'] = true;
        $catalog['default_rate'] = $default;

        return ['hash' => hash('sha256', json_encode($catalog, JSON_THROW_ON_ERROR)), 'data' => $catalog];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items  a basket
     * @param  array<int, true>|null  $soldOut  from soldOut(), when it is already known
     *
     * @throws PosException when a dish is no longer sold or has run out
     */
    public function checkForSale(Shop $shop, array $items, array $catalog, ?array $soldOut = null): void
    {
        $soldOut ??= $this->soldOut($shop, $catalog);
        $menu = array_column($catalog['items'], null, 'id');
        foreach ($items as $row) {
            if (($menu[$row['item_id']]['hidden'] ?? true)) {
                throw new PosException('Something in your basket is no longer on the menu.', 'menu_changed', 409);
            }
            foreach ([$row['item_id'], ...array_column($row['choices'] ?? [], 'item_id')] as $id) {
                if (isset($soldOut[$id])) {
                    throw new PosException("Sorry, {$menu[$id]['name']} has just sold out.", 'menu_changed', 409);
                }
            }
        }
    }

    /** @return array<string, mixed> what the browser gets: no recipes or hidden items, and what is sold out */
    public function forBrowser(Shop $shop): array
    {
        ['hash' => $hash, 'data' => $catalog] = $this->current($shop);
        $soldOut = $this->soldOut($shop, $catalog);
        $used = array_flip(array_merge([], ...array_map(fn (array $item) => $item['hidden'] ? [] : array_merge([], ...array_map(fn (array $slot) => array_column($slot['options'], 'item_id'), $item['slots'])), $catalog['items'])));

        $catalog['items'] = array_values(array_map(fn (array $item) => $item + ['sold_out' => isset($soldOut[$item['id']])],
            array_filter($catalog['items'], fn (array $item) => ! $item['hidden'] || isset($used[$item['id']]))));
        foreach ($catalog['groups'] as $g => $group) {
            $catalog['groups'][$g]['modifiers'] = array_map(fn (array $modifier) => array_diff_key($modifier, ['ingredient_id' => 1, 'ingredient_qty' => 1]), $group['modifiers']);
        }
        $shown = $photos = [];
        foreach ($catalog['items'] as $item) {
            if (! $item['hidden']) {
                $shown[$item['category_id']] = true;
                $photos[$item['category_id']] ??= $item['image'];
            }
        }
        $details = Category::where('shop_id', $shop->id)->get(['id', 'description', 'image_path'])->keyBy('id');
        $catalog['categories'] = array_values(array_map(fn (array $category) => $category + [
            'description' => $details[$category['id']]->description,
            'image' => $details[$category['id']]->image_path ? asset('storage/'.$details[$category['id']]->image_path) : $photos[$category['id']],
        ], array_filter($catalog['categories'], fn (array $category) => isset($shown[$category['id']]))));

        return ['hash' => $hash] + $catalog;
    }

    /**
     * Only what an app shows. Prices are calculated by the server, so VAT rates and fees stay out.
     *
     * @return array<string, mixed>
     */
    public function forApp(Shop $shop): array
    {
        $menu = $this->forBrowser($shop);
        $shown = collect($menu['items'])->where('hidden', false)->values();
        $lists = self::highlights($shown);

        return [
            'highlights' => $lists->map(fn (array $list) => ['id' => $list['id'], 'name' => $list['name'], 'items' => $list['items']->pluck('id')])->all(),
            'suggestions' => $lists->flatMap(fn (array $list) => $list['items'])->where('sold_out', false)->pluck('id')->unique()->values()->all(),
            'categories' => array_map(fn (array $category) => $category + ['items' => $shown->where('category_id', $category['id'])->pluck('id')->values()], $menu['categories']),
            'items' => array_map(fn (array $item) => [
                'id' => $item['id'], 'type' => $item['type'], 'name' => $item['name'], 'description' => $item['description'], 'image' => $item['image'],
            ] + $this->appPrices($item) + [
                'sold_out' => $item['sold_out'], 'only_in_meals' => $item['hidden'],
                // What a meal contains depends on the dishes chosen in it. An empty list would read as "none".
                'allergens' => $item['type'] === 'combo' ? null : $item['allergens'],
                'groups' => $item['groups'], 'slots' => $item['slots'],
            ], $menu['items']),
            'groups' => $menu['groups'],
        ];
    }

    /** @return array<string, int> */
    protected function appPrices(array $item): array
    {
        return ['price' => $item['takeaway']];
    }

    /**
     * The shop's "Most liked" and "Featured" dishes, in the order it chose. Empty lists are left out.
     *
     * @param  Collection<int, array<string, mixed>>  $items  what customers can order
     * @return Collection<int, array{id: string, name: string, highlight: true, items: Collection<int, array<string, mixed>>}>
     */
    public static function highlights(Collection $items, int $count = MenuItem::MAX_HIGHLIGHTS): Collection
    {
        return collect(MenuItem::HIGHLIGHTS)
            ->map(fn (string $name, string $list) => ['id' => $list, 'name' => $name, 'highlight' => true, 'items' => $items->whereNotNull($list)->sortBy($list)->take($count)->values()])
            ->filter(fn (array $list) => $list['items']->isNotEmpty())->values();
    }

    /** @return array<int, true> only for shops that refuse sales when ingredients run out */
    public function soldOut(Shop $shop, array $catalog): array
    {
        if (! $shop->block_out_of_stock) {
            return [];
        }
        $stock = ShopStock::where('shop_id', $shop->id)->pluck('quantity', 'ingredient_id');
        $out = [];
        foreach (MenuItem::with('recipes')->where('shop_id', $shop->id)->where('type', 'item')->get() as $item) {
            if ($item->recipes->contains(fn ($line) => bccomp((string) ($stock[$line->ingredient_id] ?? '0'), $line->quantity_required, 4) < 0)) {
                $out[$item->id] = true;
            }
        }
        foreach ($catalog['items'] as $item) {
            foreach ($item['slots'] as $slot) {
                if (array_diff_key(array_flip(array_column($slot['options'], 'item_id')), $out) === []) {
                    $out[$item['id']] = true;
                }
            }
        }

        return $out;
    }
}
