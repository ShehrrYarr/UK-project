<?php

namespace App\Support;

use App\Models\MenuItem;
use App\Models\Review;
use App\Models\Shop;
use App\Models\Storefront;
use App\Models\Tenant;
use App\Services\OnlineMenu;
use App\Services\ShopFinder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Everything a storefront view needs. Empty settings fall back to the template's own text, colours and photos. */
class StorePage
{
    public readonly string $template;

    /** @var array<string, mixed> */
    public readonly array $content;

    /** @var array<string, string> */
    public readonly array $defaults;

    /** The menu on show. Before a shop is chosen this is only a sample from the first open shop. */
    public readonly ?Shop $shop;

    /** @var array<string, mixed>|null */
    public readonly ?array $menu;

    /** @var Collection<int, array<string, mixed>> */
    public readonly Collection $shops;

    private ?Collection $reviews = null;

    public function __construct(
        public readonly Tenant $tenant,
        Storefront $storefront,
        public readonly StoreVisit $visit,
        private ShopFinder $finder,
        OnlineMenu $menus,
        public readonly bool $preview = false,
        ?string $previewTemplate = null,
    ) {
        $this->template = StoreTemplates::key($previewTemplate ?? ($preview ? $storefront->template : $storefront->published_template));
        $this->defaults = StoreTemplates::get($this->template);
        $this->content = array_replace_recursive(Storefront::blankContent(), ($preview ? $storefront->content : $storefront->published_content) ?? []);

        $shops = $finder->shops();
        $this->shops = $shops->map(fn (Shop $shop) => $finder->describe($shop));
        $this->shop = $preview ? null : $visit->shop();
        $sample = $this->shop ?? $shops->first() ?? ($preview ? Shop::with(['hours', 'deliveryAreas'])->where('is_active', true)->orderBy('id')->first() : null);
        $this->menu = $sample ? $menus->forBrowser($sample) : null;
    }

    public function text(string $key): string
    {
        return ($this->content[$key] ?? '') !== '' ? (string) $this->content[$key] : ($this->defaults[$key] ?? '');
    }

    public function image(string $which): string
    {
        $path = $this->content["{$which}_image"];

        return $path ? asset('storage/'.$path) : asset('assets/images/store/'.$this->defaults[$which].'.jpg');
    }

    /** @param 'front'|'menu' $page */
    public function link(string $page): string
    {
        return $this->preview
            ? route('store.preview', ['page' => $page, 'template' => $this->template])
            : route($page === 'menu' ? 'store.menu' : 'store.home');
    }

    public function shows(string $section): bool
    {
        return (bool) ($this->content['sections'][$section] ?? true);
    }

    /** The template's colour variables, with text colours that stay readable on whatever the brand picked. */
    public function colours(): string
    {
        $brand = $this->colour('brand');
        $accent = $this->colour('accent');

        return "--brand:{$brand};--on-brand:".StoreTemplates::textOn($brand).";--accent:{$accent};--on-accent:".StoreTemplates::textOn($accent);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function items(): Collection
    {
        return collect($this->menu['items'] ?? [])->reject(fn (array $item) => $item['hidden'])->values();
    }

    /**
     * The shop's "Most liked" and "Featured" dishes, in the order it chose. Empty lists are left out.
     *
     * @return Collection<int, array{id: string, name: string, highlight: true, items: Collection<int, array<string, mixed>>}>
     */
    public function highlights(int $count = MenuItem::MAX_HIGHLIGHTS): Collection
    {
        return collect(MenuItem::HIGHLIGHTS)
            ->map(fn (string $name, string $list) => ['id' => $list, 'name' => $name, 'highlight' => true, 'items' => $this->items()->whereNotNull($list)->sortBy($list)->take($count)->values()])
            ->filter(fn (array $list) => $list['items']->isNotEmpty())->values();
    }

    /** @return Collection<int, array<string, mixed>> the whole menu page: the highlights, then every category */
    public function sections(): Collection
    {
        return $this->highlights()->concat($this->categories());
    }

    /** @return Collection<int, array{id: int, name: string, items: Collection<int, array<string, mixed>>}> */
    public function categories(): Collection
    {
        $items = $this->items()->groupBy('category_id');

        return collect($this->menu['categories'] ?? [])->map(fn (array $category) => $category + ['items' => $items[$category['id']] ?? collect()]);
    }

    /** @return Collection<int, Review> reviews the brand chose to show */
    public function reviews(): Collection
    {
        return $this->reviews ??= Review::with('shop')->where('is_shown', true)->latest()->limit(6)->get();
    }

    /** Every review counts here, shown or not, so the choice above cannot mislead anyone. */
    public function reviewSummary(): string
    {
        $all = Review::selectRaw('count(*) as total, avg(rating) as average')->toBase()->first();

        return "Chosen by {$this->tenant->name} from {$all->total} ".Str::plural('review', $all->total).'. The average of all of them is '.number_format((float) $all->average, 1).' out of 5.';
    }

    /** @return array<string, string> */
    public function social(): array
    {
        return array_filter(['Instagram' => $this->content['instagram'], 'Facebook' => $this->content['facebook'], 'TikTok' => $this->content['tiktok']]);
    }

    /** @return array<string, mixed> for store.js */
    public function forBrowser(): array
    {
        $shop = $this->shop ? $this->finder->describe($this->shop) : null;

        return [
            'brand' => $this->tenant->slug, 'preview' => $this->preview, 'shop' => $shop, 'shops' => $this->shops, 'menu' => $this->menu,
            'postcode' => $this->visit->postcode(), 'csrf' => csrf_token(),
            'refill' => $this->preview ? null : session()->pull('store-refill'), // an old order going back in the basket
            'map' => ['tiles' => config('services.map.tiles'), 'attribution' => config('services.map.attribution'), 'files' => asset('assets/libs/leaflet')],
            'urls' => ['near' => route('store.near'), 'choose' => route('store.choose'), 'menu' => route('store.menu'), 'checkout' => $this->preview ? '#' : route('store.checkout')],
        ];
    }

    private function colour(string $which): string
    {
        $chosen = (string) $this->content["{$which}_color"];

        return preg_match('/^#[0-9a-f]{6}$/i', $chosen) ? $chosen : $this->defaults[$which];
    }
}
