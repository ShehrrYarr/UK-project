<?php

namespace Tests;

use App\Enums\Unit;
use App\Enums\UserRole;
use App\Models\DeliveryArea;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\OnlineOrder;
use App\Models\Shop;
use App\Models\ShopHours;
use App\Models\ShopStock;
use App\Models\Storefront;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OnlineOrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** One brand with an open storefront, a shop that always takes orders, and a £5.50 burger. */
trait BuildsOnlineShop
{
    use BuildsTenants;

    protected Tenant $tenant;

    protected Shop $shop;

    protected MenuItem $burger;

    protected Ingredient $beef;

    protected User $admin;

    protected function buildOnlineShop(): void
    {
        Cache::flush();
        $this->tenant = $this->makeTenant('grill-house');
        $this->context()->set($this->tenant);
        TaxRate::create(['name' => 'Standard', 'rate' => '20', 'is_default' => true]);
        $this->shop = $this->makeShop('CAM', ['online_enabled' => true, 'collection_enabled' => true, 'delivery_enabled' => true, 'pay_on_collection' => true, 'pay_on_delivery' => false,
            'auto_accept' => false, 'accept_minutes' => 5, 'latitude' => 51.5413, 'longitude' => -0.1434, 'address' => "45 High Street\nLondon", 'postcode' => 'NW1 8AB', 'phone' => '020 7946 0101']);
        DeliveryArea::create(['shop_id' => $this->shop->id, 'type' => 'distance', 'max_miles' => '3', 'fee' => '2.50', 'min_order' => '10.00']);
        foreach (['collection', 'delivery'] as $service) {
            foreach (range(1, 7) as $day) {
                ShopHours::create(['shop_id' => $this->shop->id, 'service' => $service, 'weekday' => $day, 'opens' => '00:00', 'closes' => '00:00']);
            }
        }
        $this->beef = $this->makeIngredient('Beef', Unit::Gram, '0.01');
        ShopStock::create(['shop_id' => $this->shop->id, 'ingredient_id' => $this->beef->id, 'quantity' => '1000']);
        $this->burger = $this->makeMenuItem($this->shop, 'Burger', [$this->beef->id => '100']);
        $this->admin = $this->makeUser(UserRole::ShopAdmin, $this->shop);
        $storefront = Storefront::current();
        $storefront->update(['template' => 'bold', 'is_live' => true]);
        $storefront->publish();
        URL::defaults(['tenant_slug' => 'grill-house']);
        Http::preventStrayRequests();
        Http::fake(['*/postcodes/NW1%208AB' => Http::response(['result' => ['latitude' => 51.5413, 'longitude' => -0.1434]])]);
    }

    protected function choose(string $service = 'collection'): void
    {
        $this->postJson('/grill-house/choose-shop-online', ['shop_id' => $this->shop->id, 'service' => $service, 'postcode' => 'NW1 8AB'])->assertOk();
    }

    /** @return array<string, mixed> two burgers at £5.50 */
    protected function basket(array $changes = []): array
    {
        return $changes + ['uuid' => (string) Str::uuid(), 'shop_id' => $this->shop->id, 'service' => 'collection', 'payment' => 'in_person', 'total' => 1100, 'tip' => 0,
            'name' => 'Sam Example', 'phone' => '07700 900123', 'email' => 'sam@example.com', 'items' => [['item_id' => $this->burger->id, 'quantity' => 2, 'modifiers' => [], 'choices' => []]]];
    }

    /** @return array<string, mixed> the same with £2.50 delivery */
    protected function delivery(array $changes = []): array
    {
        return $this->basket($changes + ['service' => 'delivery', 'payment' => 'card', 'total' => 1350, 'address_line1' => '1 High Street', 'town' => 'London']);
    }

    protected function send(array $basket): TestResponse
    {
        return $this->postJson('/grill-house/checkout', $basket);
    }

    protected function paidDelivery(int $tip = 0): OnlineOrder
    {
        $this->choose('delivery');
        $token = $this->send($this->delivery(['tip' => $tip]))->assertOk()->json('token');
        $this->postJson("/grill-house/order/{$token}/test-payment")->assertOk();

        return OnlineOrder::where('token', $token)->sole();
    }

    protected function service(): OnlineOrderService
    {
        return app(OnlineOrderService::class);
    }

    protected function acceptedDelivery(int $tip = 0): OnlineOrder
    {
        return $this->service()->accept($this->paidDelivery($tip), $this->admin)->load(['order', 'shop']);
    }
}
