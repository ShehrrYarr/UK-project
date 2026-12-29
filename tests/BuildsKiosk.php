<?php

namespace Tests;

use App\Enums\Unit;
use App\Enums\UserRole;
use App\Models\KioskOrder;
use App\Models\MenuItem;
use App\Models\Shift;
use App\Models\ShopStock;
use App\Models\Till;
use App\Models\User;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** The online shop with a kiosk in it, an open till and a £6.00 / £5.50 burger. */
trait BuildsKiosk
{
    use BuildsOnlineShop;

    protected string $token;

    protected Shift $shift;

    protected User $cashier;

    protected string $kioskId = '55555555-5555-4555-8555-555555555555';

    protected string $tillId = '66666666-6666-4666-8666-666666666666';

    protected function buildKiosk(): void
    {
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
        $this->admin->setPin('2468');
        $this->admin->save();
        $this->cashier = $this->makeUser(UserRole::Cashier, $this->shop);
        $this->cashier->setPin('1357');
        $this->cashier->save();
        $till = Till::create(['shop_id' => $this->shop->id, 'name' => 'Front', 'code' => 'T1', 'device_id' => $this->tillId]);
        $this->shift = Shift::create(['shop_id' => $this->shop->id, 'till_id' => $till->id, 'opened_by' => $this->cashier->id, 'opened_at' => now(), 'opening_cash' => '50.00'])->refresh();
        $this->token = $this->linkKiosk($this->kioskId);
    }

    protected function linkKiosk(string $device): string
    {
        $token = $this->api('POST', '/login', ['app' => 'kiosk', 'brand' => 'grill-house', 'email' => $this->admin->email, 'password' => 'password', 'device_id' => $device, 'device_name' => 'Kiosk 1'], null)->assertCreated()->json('token');
        $this->api('POST', '/kiosk/link', ['shop_id' => $this->shop->id], $token)->assertOk();

        return $token;
    }

    /** A request from an app: no session, no cookies, only a token. */
    protected function api(string $method, string $path, array $data = [], ?string $token = ''): TestResponse
    {
        $token = $token === '' ? $this->token : $token;
        app('auth')->forgetGuards();
        $this->context()->clear();
        URL::defaults(['tenant_slug' => null]);
        $response = $this->json($method, "/api/v1{$path}", $data, $token === null ? [] : ['Authorization' => "Bearer {$token}", 'X-App-Version' => '1.0.0']);
        $this->context()->set($this->tenant, $this->shop);

        return $response;
    }

    /** @return array<string, mixed> two burgers to eat in, £12.00 */
    protected function meal(array $changes = []): array
    {
        return $changes + ['uuid' => (string) Str::uuid(), 'order_type' => 'eat_in', 'payment' => 'counter', 'total' => 1200,
            'items' => [['item_id' => $this->burger->id, 'quantity' => 2, 'modifiers' => [], 'choices' => []]]];
    }

    protected function ordered(array $changes = []): KioskOrder
    {
        $uuid = $this->api('POST', '/kiosk/orders', $this->meal($changes))->assertCreated()->json('uuid');

        return KioskOrder::where('client_uuid', $uuid)->sole();
    }

    protected function paidByCard(array $changes = []): KioskOrder
    {
        $kiosk = $this->ordered(['payment' => 'card'] + $changes);
        $this->api('POST', "/kiosk/orders/{$kiosk->client_uuid}/test-payment", ['approve' => true])->assertOk()->assertJsonPath('state', 'done');

        return $kiosk->refresh();
    }

    protected function stock(): string
    {
        return (string) ShopStock::where('shop_id', $this->shop->id)->where('ingredient_id', $this->beef->id)->value('quantity');
    }

    protected function fries(array $changes = []): MenuItem
    {
        $potato = $this->makeIngredient('Potato', Unit::Gram, '0.001');
        ShopStock::create(['shop_id' => $this->shop->id, 'ingredient_id' => $potato->id, 'quantity' => '1000']);

        return $this->makeMenuItem($this->shop, 'Fries', [$potato->id => '150'], $changes + ['price_eat_in' => '3.00', 'price_takeaway' => '2.80']);
    }
}
