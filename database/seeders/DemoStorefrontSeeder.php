<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\DeliveryArea;
use App\Models\MenuItem;
use App\Models\PromoCode;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\Storefront;
use App\Models\Tenant;
use App\Models\User;
use App\Support\LoyaltyRules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** Opens the demo brand's storefront. Safe to run again on an existing demo database. */
class DemoStorefrontSeeder extends Seeder
{
    /** Dish => [photo, featured] */
    private const PHOTOS = [
        'Classic Zinger Burger' => ['item-chicken-burger', true],
        'Double Cheese Smash Burger' => ['item-smash-burger', true],
        'Peri-Peri Chicken Wrap' => ['item-wrap', true],
        'Fries' => ['item-fries', false],
        'Loaded Fries' => ['item-loaded-fries', true],
        'Chicken Bites' => ['item-chicken-bites', true],
        'Soft Drink Can' => ['item-cola', false],
        'Lemonade Can' => ['item-lemonade', false],
        'Still Water' => ['item-water', false],
        'Burger Meal' => ['burger-meal', true],
    ];

    public function run(TenantContext $context): void
    {
        $tenant = Tenant::where('slug', 'burger-craft-uk')->firstOrFail();
        $tenant->plan?->update(['online_ordering' => true]);
        $context->runAs($tenant, fn () => $this->open());
    }

    private function open(): void
    {
        foreach (self::PHOTOS as $name => [$photo, $featured]) {
            $path = "menu/demo/{$photo}.jpg";
            Storage::disk('public')->put($path, file_get_contents(public_path("assets/images/store/{$photo}.jpg")));
            MenuItem::where('name', $name)->whereNull('image_path')->update(['image_path' => $path, 'is_featured' => $featured]);
        }

        $this->shop('CAM', 51.541552, -0.145694, 'distance');
        $this->shop('MAN', 53.480014, -2.234562, 'postcode');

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
                'about_text' => "We press fresh British beef onto a very hot grill and serve it straight away. The buns are baked every morning and the chips are cut in the shop.\n\nTwo shops, one short menu, done properly.",
                'offers' => [['title' => '10% off your first order', 'text' => 'On orders over £10, collection or delivery.', 'code' => 'WELCOME10']],
                'instagram' => 'https://www.instagram.com/', 'facebook' => 'https://www.facebook.com/',
            ]]);
            $storefront->publish();
        }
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
