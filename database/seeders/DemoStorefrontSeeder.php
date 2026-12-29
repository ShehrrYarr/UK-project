<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\DeliveryArea;
use App\Models\MenuItem;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\Storefront;
use App\Models\Tenant;
use App\Models\TvScreen;
use App\Models\User;
use App\Support\LoyaltyRules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** Opens the demo brand's storefront. Safe to run again on an existing demo database. */
class DemoStorefrontSeeder extends Seeder
{
    public function run(TenantContext $context): void
    {
        $tenant = Tenant::where('slug', 'burger-craft-uk')->firstOrFail();
        $context->runAs($tenant, fn () => $this->open());
    }

    private function open(): void
    {
        foreach (DemoMenu::photos() as $name => $photo) {
            $path = "menu/demo/{$photo}.jpg";
            Storage::disk('public')->put($path, file_get_contents(public_path("assets/images/store/{$photo}.jpg")));
            MenuItem::where('name', $name)->whereNull('image_path')->update(['image_path' => $path]);
        }

        foreach (['liked_rank' => DemoMenu::LIKED, 'featured_rank' => DemoMenu::FEATURED] as $rank => $names) {
            foreach ($names as $place => $name) {
                MenuItem::where('name', $name)->update([$rank => $place]);
            }
        }

        $this->shop('CAM', 51.541552, -0.145694, 'distance');
        $this->shop('MAN', 53.480014, -2.234562, 'postcode');

        $this->tvs();

        $this->driver('Leo Grant', 'camden.driver@burgercraft.co.uk', 'CAM');

        PromoCode::firstOrCreate(['code' => 'WELCOME10'], ['type' => 'percent', 'value' => '10', 'min_spend' => '10', 'for_whom' => 'first']);
        $context = app(TenantContext::class);
        if ($context->tenant()->loyalty === null) {
            $context->tenant()->update(['loyalty' => ['enabled' => true] + LoyaltyRules::DEFAULTS]);
        }

        $storefront = Storefront::current();
        if (! $storefront->published_at) {
            $storefront->update(['is_live' => true, 'content' => [
                'about_title' => 'Smashed to order since 2019',
                'about_text' => "We press fresh British beef onto a very hot grill and serve it straight away. The buns come from a local bakery and the fries are cooked to order.\n\nBeef, chicken, fish and veggie burgers, wraps, salads and proper milkshakes, in Camden and Manchester.",
                'offers' => [['title' => '10% off your first order', 'text' => 'On orders over £10, pickup or delivery.', 'code' => 'WELCOME10']],
                'instagram' => 'https://www.instagram.com/', 'facebook' => 'https://www.facebook.com/',
            ]]);
            $storefront->publish();
        }
    }

    /** Three TVs above the counter in Camden, waiting to be connected. */
    private function tvs(): void
    {
        $context = app(TenantContext::class);
        $context->runAs($context->tenant(), function () {
            if (TvScreen::exists()) {
                return;
            }
            $categories = Category::pluck('id', 'name');
            foreach ([
                'Left' => [0, ['Meals', 'Beef Burgers', 'Chicken Burgers']],
                'Right' => [0, ['Wraps', 'Chicken', 'Fish and Veggie', 'Salads', 'Kids', 'Sides', 'Dips']],
                'Beside the door' => [90, ['Desserts', 'Milkshakes', 'Drinks']],
            ] as $name => [$turn, $names]) {
                TvScreen::create(['name' => $name, 'turn' => $turn, 'playlist' => array_merge($turn ? ['featured'] : [], array_map(fn (string $category) => "category:{$categories[$category]}", $names))]);
            }
        }, Shop::where('code', 'CAM')->firstOrFail());
    }

    private function driver(string $name, string $email, string $shop): void
    {
        if (User::where('email', $email)->exists()) {
            return;
        }
        $driver = new User(['name' => $name, 'email' => $email, 'password' => 'password', 'is_active' => true]);
        $driver->role = UserRole::Driver;
        $driver->save();
        $driver->assignToShop(Shop::where('code', $shop)->firstOrFail());
    }

    private function shop(string $code, float $lat, float $lng, string $deliveryBy): void
    {
        $shop = Shop::where('code', $code)->firstOrFail();
        $shop->update([
            'latitude' => $lat, 'longitude' => $lng, 'online_enabled' => true, 'collection_enabled' => true, 'delivery_enabled' => true,
            'pay_on_collection' => true, 'pay_on_delivery' => true, 'delivery_by' => $deliveryBy,
        ]);
        if (ShopHours::where('shop_id', $shop->id)->exists()) {
            return;
        }
        foreach (['collection', 'delivery'] as $service) {
            foreach (range(1, 7) as $weekday) {
                ShopHours::create(['shop_id' => $shop->id, 'service' => $service, 'weekday' => $weekday, 'opens' => '00:00', 'closes' => '23:59']);
            }
        }
        $areas = $deliveryBy === 'distance'
            ? [['max_miles' => '1.0', 'fee' => '0.00', 'min_order' => '10.00'], ['max_miles' => '3.0', 'fee' => '2.50', 'min_order' => '12.00']]
            : [['postcode' => 'M1', 'fee' => '1.50', 'min_order' => '10.00'], ['postcode' => 'M2', 'fee' => '2.50', 'min_order' => '12.00']];
        foreach ($areas as $area) {
            DeliveryArea::create(['shop_id' => $shop->id, 'type' => $deliveryBy] + $area);
        }
    }
}
