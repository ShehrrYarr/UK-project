<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Storefront;
use App\Services\MenuCopier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** The pictures the customer app shows, as the brand and the shop fill them in. */
class AppPicturesTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        Storage::fake('public');
    }

    public function test_brand_adds_banners_and_offer_pictures(): void
    {
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        $page = Volt::test('tenant.settings')->set('tab', 'content')->assertSee('Banners in the app')
            ->set('bannerImage', UploadedFile::fake()->image('wide.jpg', 1200, 900))->assertHasNoErrors()->set('content.banners.0.title', 'Smashed')
            ->call('addOffer')->set('content.offers.0.title', 'Two for one')->set('offerImages.0', UploadedFile::fake()->image('offer.png', 600, 600))->set('content.offers.0.last_day', '2027-01-31')
            ->call('publish')->assertHasNoErrors();
        $content = Storefront::current()->published_content;
        $this->assertSame(['Smashed', 'Two for one', '2027-01-31'], [$content['banners'][0]['title'], $content['offers'][0]['title'], $content['offers'][0]['last_day']]);
        Storage::disk('public')->assertExists([$content['banners'][0]['image'], $content['offers'][0]['image']]);
        $this->assertStringStartsWith("storefront/{$this->tenant->id}/", $content['banners'][0]['image']);

        $page->set('bannerImage', UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf'))->assertHasErrors('bannerImage');
        $page->set('content.offers.0.last_day', 'soon')->call('save')->assertHasErrors('content.offers.0.last_day')->set('content.offers.0.last_day', '');
        $page->call('removeOfferImage', 0)->call('removeBanner', 0)->call('save')->assertHasNoErrors();
        $this->assertSame([[], null], [Storefront::current()->content['banners'], Storefront::current()->content['offers'][0]['image']]);
    }

    public function test_a_path_typed_by_hand_is_not_accepted(): void
    {
        Storage::disk('public')->put('storefront/999/theirs.jpg', 'x');
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));
        Volt::test('tenant.settings')->set('content.banners', [['title' => 'A', 'image' => 'storefront/999/theirs.jpg'], ['title' => 'B', 'image' => '../../.env']])
            ->set('content.offers', [['title' => 'C', 'image' => 'storefront/999/theirs.jpg']])->call('save')->assertHasNoErrors();
        $this->assertSame([[], null], [Storefront::current()->content['banners'], Storefront::current()->content['offers'][0]['image']]);
    }

    public function test_shop_gives_a_category_a_picture_and_text_and_a_copy_keeps_them(): void
    {
        $this->context()->set($this->tenant, $this->shop);
        $this->actingAs($this->admin);
        URL::defaults(['shop' => $this->shop->id]);
        $category = Category::sole();
        $page = Volt::test('shop.menu')->call('editCategory', $category->id)->set('form.description', 'From the grill')->set('image', UploadedFile::fake()->image('food.webp', 400, 400))
            ->call('saveCategory')->assertHasNoErrors();
        $category->refresh();
        $this->assertSame(['Food', 'From the grill'], [$category->name, $category->description]);
        Storage::disk('public')->assertExists($category->image_path);

        $this->context()->set($this->tenant);
        $copy = $this->makeShop('MAN');
        app(MenuCopier::class)->copy($this->shop, $copy);
        $this->assertSame([$category->description, $category->image_path], array_values(Category::where('shop_id', $copy->id)->sole()->only(['description', 'image_path'])));

        $this->context()->set($this->tenant, $this->shop);
        $page->call('editCategory', $category->id)->call('removeCategoryImage')->assertSet('currentImage', null);
        $this->assertNull($category->refresh()->image_path);
        $this->assertNotNull($this->context()->runAs($this->tenant, fn () => Category::where('shop_id', $copy->id)->sole()->image_path));
        $page->call('editCategory')->assertSet('form.description', '')->set('form.name', 'Drinks')->call('saveCategory')->assertHasNoErrors();
        $this->assertNull(Category::where('name', 'Drinks')->sole()->description);
    }
}
