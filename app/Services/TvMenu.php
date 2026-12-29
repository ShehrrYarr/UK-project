<?php

namespace App\Services;

use App\Exceptions\PosException;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Shop;
use App\Models\Storefront;
use App\Models\TvPoster;
use App\Models\TvScreen;
use App\Support\Decimal;
use App\Support\StoreTemplates;
use App\Tenancy\TenantContext;

/**
 * What a TV in the shop shows. Prices come from OrderPricer, the till's own calculation, so they cannot differ
 * from what the customer pays. They always include VAT, also when the till adds it on top.
 */
class TvMenu
{
    public const ALLERGY = 'Food allergy or intolerance? Please ask our staff before you order.';

    public function __construct(private MenuCatalog $menus, private OnlineMenu $online, private OrderPricer $pricer, private TenantContext $context) {}

    /** @return array<string, mixed> money in pence */
    public function forScreen(Shop $shop, TvScreen $screen): array
    {
        $tenant = $this->context->tenant();
        $storefront = Storefront::first();
        $catalog = $this->menus->build($shop);

        return [
            'brand' => ['name' => $tenant->name, 'logo' => $tenant->logoUrl()],
            'colours' => StoreTemplates::colours($storefront?->published_template, $storefront?->published_content ?? []),
            'shop' => $shop->name,
            'screen' => $screen->name,
            'turn' => $screen->turn,
            'seconds' => $screen->seconds,
            'slides' => $this->slides($shop, $screen, $catalog),
            'allergy' => self::ALLERGY,
            'fees' => self::fees($catalog),
        ];
    }

    /** @return array<string, string> everything the manager can put on a TV, by its name in the playlist */
    public function choices(Shop $shop): array
    {
        $choices = MenuItem::HIGHLIGHTS;
        foreach (Category::where('shop_id', $shop->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get() as $category) {
            $choices["category:{$category->id}"] = $category->name;
        }
        foreach (TvPoster::where('shop_id', $shop->id)->orderBy('name')->get() as $poster) {
            $choices["poster:{$poster->id}"] = "Poster: {$poster->name}";
        }

        return $choices;
    }

    /** @return list<array<string, mixed>> without anything that is empty, switched off or deleted since */
    private function slides(Shop $shop, TvScreen $screen, array $catalog): array
    {
        $soldOut = $this->online->soldOut($shop, $catalog);
        $settings = MenuItem::where('shop_id', $shop->id)->get(['id', 'is_on_tv', ...array_map(fn (string $list) => "{$list}_rank", array_keys(MenuItem::HIGHLIGHTS))])->keyBy('id');
        $posters = TvPoster::where('shop_id', $shop->id)->get()->keyBy('id');
        $categories = array_column($catalog['categories'], 'name', 'id');
        // Automatic fees are named on the screen, not hidden in a price.
        $priceList = ['fees' => []] + $catalog;
        $dishes = collect($catalog['items'])->filter(fn (array $item) => $settings[$item['id']]->is_on_tv)
            ->map(fn (array $item) => $this->dish($item, $priceList, isset($soldOut[$item['id']])))->filter();

        $slides = [];
        foreach ($screen->playlist as $entry) {
            [$kind, $id] = explode(':', $entry) + [1 => 0];
            if ($kind === 'poster') {
                if ($poster = $posters->get((int) $id)) {
                    $slides[] = ['type' => 'poster', 'id' => $entry, 'title' => $poster->name, 'image' => asset('storage/'.$poster->image_path), 'seconds' => $poster->seconds];
                }

                continue;
            }
            $title = $kind === 'category' ? ($categories[(int) $id] ?? null) : (MenuItem::HIGHLIGHTS[$kind] ?? null);
            $items = $kind === 'category'
                ? $dishes->where('category_id', (int) $id)
                : $dishes->filter(fn (array $dish) => isset(MenuItem::HIGHLIGHTS[$kind]) && $settings[$dish['id']]->{"{$kind}_rank"} !== null)->sortBy(fn (array $dish) => $settings[$dish['id']]->{"{$kind}_rank"});
            if ($title !== null && $items->isNotEmpty()) {
                $slides[] = ['type' => 'menu', 'id' => $entry, 'title' => $title, 'items' => $items->map(fn (array $dish) => array_diff_key($dish, ['category_id' => 1]))->values()->all()];
            }
        }

        return $slides;
    }

    /** @return array<string, mixed>|null */
    private function dish(array $item, array $catalog, bool $soldOut): ?array
    {
        [$row, $from] = $this->cheapest($item, $catalog);
        $prices = [];
        foreach ($row === null ? [] : ['eat_in', 'takeaway'] as $type) {
            try {
                $prices[$type] = $this->pricer->price($catalog, ['order_type' => $type, 'items' => [$row]])['total'];
            } catch (PosException) {
                $row = null; // the till cannot sell it like this either
                break;
            }
        }

        return [
            'id' => $item['id'], 'category_id' => $item['category_id'], 'name' => $item['name'], 'description' => $item['description'], 'image' => $item['image'],
            'eat_in' => $prices['eat_in'] ?? null, 'takeaway' => $prices['takeaway'] ?? null, 'from' => $from, 'sold_out' => $soldOut || $row === null,
        ];
    }

    /**
     * One of this dish as cheap as the till can sell it, and whether a choice the customer has to make can cost more.
     *
     * @return array{array<string, mixed>|null, bool}
     */
    private function cheapest(array $item, array $catalog): array
    {
        [$modifiers, $from] = $this->cheapestModifiers($item, $catalog);
        $choices = [];
        foreach ($item['slots'] as $slot) {
            $options = collect($slot['options'])->sortBy([['upcharge', 'asc'], ['default', 'desc']]);
            if ($options->isEmpty()) {
                return [null, false]; // every dish for this part of the meal is off sale
            }
            $part = collect($catalog['items'])->firstWhere('id', $options->first()['item_id']);
            $choices[] = ['slot_id' => $slot['id'], 'item_id' => $part['id'], 'modifiers' => $this->cheapestModifiers($part, $catalog)[0]];
        }

        return [['item_id' => $item['id'], 'quantity' => 1, 'modifiers' => $modifiers, 'choices' => $choices], $from];
    }

    /** @return array{list<int>, bool} the least a customer must choose, such as a size */
    private function cheapestModifiers(array $item, array $catalog): array
    {
        $chosen = [];
        $from = false;
        foreach ($catalog['groups'] as $group) {
            if ($group['min'] > 0 && in_array($group['id'], $item['groups'], true)) {
                $options = collect($group['modifiers'])->sortBy('price');
                array_push($chosen, ...$options->take($group['min'])->pluck('id'));
                $from = $from || $options->pluck('price')->unique()->count() > 1;
            }
        }

        return [$chosen, $from];
    }

    /** @return list<string> UK rules: a charge nobody can avoid has to be as clear as the prices */
    public static function fees(array $catalog): array
    {
        $notes = [];
        foreach ($catalog['fees'] as $fee) {
            if (! $fee['automatic'] || $fee['value'] === 0) {
                continue;
            }
            // With VAT, as the till charges it.
            $vat = $catalog['prices_include_vat'] ? 0 : $fee['rate'];
            $amount = $fee['type'] === 'fixed'
                ? Decimal::gbp(Decimal::fromPence($fee['value'] + intdiv(2 * $fee['value'] * $vat + 10000, 20000)))
                : qty(Decimal::fromPence($fee['value'])).'%';
            $notes[] = "{$fee['name']}: {$amount} is added to ".match ($fee['applies_to']) {
                'eat_in' => 'Eat In orders.', 'takeaway' => 'Takeaway orders.', default => 'every order.',
            };
        }

        return $notes;
    }
}
