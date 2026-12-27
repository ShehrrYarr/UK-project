<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\Storefront;
use App\Services\OnlineMenu;
use App\Support\StoreTemplates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

class HighlightsTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
    }

    private function page()
    {
        $this->context()->set($this->tenant, $this->shop);
        $this->actingAs($this->admin);

        return Volt::test('shop.highlights');
    }

    /** @return list<string> */
    private function names(string $list): array
    {
        return MenuItem::whereNotNull("{$list}_rank")->orderBy("{$list}_rank")->pluck('name')->all();
    }

    public function test_shop_admin_adds_orders_and_removes_dishes(): void
    {
        $wrap = $this->makeMenuItem($this->shop, 'Wrap', []);
        $fries = $this->makeMenuItem($this->shop, 'Fries 50%', []);
        $page = $this->page()->assertSee('No dishes yet')->set('search.liked', 'wra')->assertSee('Wrap')->assertDontSee('Fries 50%')
            ->call('add', 'liked', $wrap->id)->assertSet('search.liked', '')->call('add', 'liked', $this->burger->id)->call('add', 'liked', $fries->id)->call('add', 'liked', $wrap->id);
        $this->assertSame(['Wrap', 'Burger', 'Fries 50%'], $this->names('liked'));

        $page->call('move', 'liked', $fries->id, -1)->call('move', 'liked', $wrap->id, -1);
        $this->assertSame(['Wrap', 'Fries 50%', 'Burger'], $this->names('liked'));
        $page->call('add', 'featured', $wrap->id)->call('remove', 'liked', $wrap->id);
        $this->assertSame([['Fries 50%', 'Burger'], ['Wrap']], [$this->names('liked'), $this->names('featured')]);

        $page->set('search.featured', '%')->assertSeeInOrder(['Featured', 'Fries 50%'])->set('search.featured', 'nothing like it')->assertSee('No other dish has that name');
    }

    public function test_a_list_holds_eight_dishes(): void
    {
        $dishes = array_map(fn (int $n) => $this->makeMenuItem($this->shop, "Dish {$n}", []), range(1, 9));
        $page = $this->page();
        foreach ($dishes as $dish) {
            $page->call('add', 'featured', $dish->id);
        }
        $page->assertDispatched('toast', type: 'error')->assertSee('This list is full');
        $this->assertCount(8, $this->names('featured'));
    }

    public function test_only_managers_of_the_shop_can_change_its_lists(): void
    {
        $url = "/grill-house/shops/{$this->shop->id}/highlights";
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Highlights');
        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get($url)->assertOk();
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->shop))->get($url)->assertForbidden();

        $this->context()->set($this->tenant);
        $theirs = $this->makeMenuItem($this->makeShop('SOHO'), 'Soho pie', []);
        $this->page()->set('search.liked', 'Soho')->assertDontSee('Soho pie');
        try {
            $this->page()->call('add', 'liked', $theirs->id);
            $this->fail('A dish of another shop was added.');
        } catch (ModelNotFoundException) {
            $this->assertSame([], $this->names('liked'));
        }
        $this->page()->call('add', 'price', $this->burger->id)->assertNotFound();
    }

    public function test_customers_see_the_lists_first_on_every_template(): void
    {
        $this->makeMenuItem($this->shop, 'Secret pie', [], ['is_online' => false, 'liked_rank' => 0]);
        $wrap = $this->makeMenuItem($this->shop, 'Wrap', [], ['liked_rank' => 1, 'featured_rank' => 0]);
        $this->burger->update(['liked_rank' => 2]);
        $this->choose();

        foreach (array_keys(StoreTemplates::ALL) as $template) {
            Storefront::current()->update(['template' => $template]);
            Storefront::current()->publish();
            $menu = $this->get('/grill-house/menu')->assertOk()->assertDontSee('Secret pie')
                ->assertSeeInOrder(['data-category="liked"', 'Wrap', 'Burger', 'data-category="featured"', 'Wrap', "data-category=\"{$wrap->category_id}\""], false)->getContent();
            $this->assertSame(2, substr_count($menu, 'class="mark">Most liked<'), "{$template}: a label in the normal menu only, and never two on one dish");
            $this->assertStringNotContainsString('class="mark">Featured<', $menu);
            $this->get('/grill-house')->assertOk()->assertSeeInOrder(['<h2>Most liked</h2>', 'Wrap', 'Burger', '<h2>Featured</h2>', 'Wrap'], false);
        }

        // The owner can switch the section off on the front page.
        $storefront = Storefront::current();
        $storefront->update(['content' => array_replace_recursive($storefront->content ?? [], ['sections' => ['featured' => false]])]);
        $storefront->publish();
        $this->get('/grill-house')->assertDontSee('<h2>Most liked</h2>', false);
    }

    public function test_an_empty_list_is_not_shown(): void
    {
        $this->choose();
        foreach (['/grill-house', '/grill-house/menu'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Most liked')->assertDontSee('Featured');
        }
        $this->burger->update(['featured_rank' => 0]);
        $this->get('/grill-house/menu')->assertDontSee('Most liked')->assertSee('data-category="featured"', false);
        $this->assertSame([null, 0], array_values(array_intersect_key(app(OnlineMenu::class)->forBrowser($this->shop)['items'][0], ['liked' => 1, 'featured' => 1])));
    }
}
