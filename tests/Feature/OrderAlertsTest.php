<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\UserRole;
use App\Models\OnlineOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

class OrderAlertsTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    private const URL = '/grill-house/order-alerts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
    }

    private function order(array $changes = []): OnlineOrder
    {
        $this->choose();

        return OnlineOrder::where('token', $this->send($this->basket($changes))->assertOk()->json('token'))->sole();
    }

    /** @return array<int, array<string, mixed>> */
    private function alerts(?User $user = null): array
    {
        return $this->actingAs($user ?? $this->admin)->getJson(self::URL)->assertOk()->json('orders');
    }

    public function test_shop_staff_accept_and_reject_from_the_popup(): void
    {
        $first = $this->order(['notes' => 'No ketchup']);
        $second = $this->order();
        $cashier = $this->makeUser(UserRole::Cashier, $this->shop);

        $alerts = $this->alerts($cashier);
        $this->assertSame([$first->id, $second->id], array_column($alerts, 'id'));
        $this->assertSame(['Pickup', 'Sam Example', 'No ketchup', '2 x Burger', '£11.00', null, null], [$alerts[0]['service'], $alerts[0]['name'], $alerts[0]['notes'], $alerts[0]['lines'][0]['text'], $alerts[0]['total'], $alerts[0]['number'], $alerts[0]['shop']]);
        $this->assertEqualsWithDelta(300, $alerts[0]['seconds_left'], 10);

        $this->postJson(self::URL."/{$first->id}/accept", ['minutes' => 2])->assertUnprocessable();
        $this->postJson(self::URL."/{$first->id}/accept", ['minutes' => 25])->assertOk()->assertJson(['message' => 'Accepted as W-0001. The kitchen has it.', 'type' => 'success']);
        $this->assertSame(OnlineOrderState::Accepted, $first->refresh()->state);
        $this->assertSame($cashier->id, $first->order->created_by);
        $this->assertEqualsWithDelta(25, now()->diffInMinutes($first->due_at), 1);
        $this->postJson(self::URL."/{$first->id}/accept", ['minutes' => 25])->assertConflict();

        $this->postJson(self::URL."/{$second->id}/reject", ['reason' => ''])->assertUnprocessable();
        $this->postJson(self::URL."/{$second->id}/reject", ['reason' => 'Too busy'])->assertOk();
        $this->assertSame([OnlineOrderState::Rejected, 'Too busy'], [$second->refresh()->state, $second->close_reason]);
        $this->assertSame([], $this->alerts());
    }

    public function test_an_order_out_of_time_is_not_shown(): void
    {
        $this->order();
        $this->assertCount(1, $this->alerts());
        $this->travel(6)->minutes();
        $this->assertSame([], $this->alerts());
    }

    public function test_automatic_orders_ring_until_someone_says_ok(): void
    {
        $this->shop->update(['auto_accept' => true]);
        $online = $this->order();
        $alerts = $this->alerts();
        $this->assertSame([[$online->id, 'W-0001', null]], array_map(fn ($order) => [$order['id'], $order['number'], $order['seconds_left']], $alerts));

        $this->postJson(self::URL."/{$online->id}/seen")->assertOk();
        $this->assertNotNull($online->refresh()->seen_at);
        $this->assertSame([], $this->alerts($this->makeUser(UserRole::Cashier, $this->shop)), 'One OK is enough for every screen.');

        $forgotten = $this->order();
        $this->assertSame([$forgotten->id], array_column($this->alerts(), 'id'));
        $this->travel(13)->hours();
        $this->assertSame([], $this->alerts());
    }

    public function test_ok_does_not_answer_a_waiting_order(): void
    {
        $online = $this->order();
        $this->actingAs($this->admin)->postJson(self::URL."/{$online->id}/seen")->assertOk();
        $this->assertCount(1, $this->alerts());
    }

    public function test_staff_only_get_orders_of_their_own_shops(): void
    {
        $online = $this->order();
        $other = $this->makeShop('SOHO');
        $elsewhere = $this->makeUser(UserRole::ShopAdmin, $other);
        $this->assertSame([], $this->alerts($elsewhere));
        foreach (['accept' => ['minutes' => 20], 'reject' => ['reason' => 'No'], 'seen' => []] as $action => $body) {
            $this->postJson(self::URL."/{$online->id}/{$action}", $body)->assertNotFound();
        }
        $this->assertSame(OnlineOrderState::Placed, $online->refresh()->state);

        $this->admin->assignToShop($other);
        $this->assertSame($this->shop->name, $this->alerts($this->admin->fresh())[0]['shop'], 'The shop is named for people who work in several.');

        $stranger = $this->makeTenant('pizza-place');
        $theirs = $this->context()->runAs($stranger, fn () => $this->makeUser(UserRole::ShopAdmin, $this->makeShop('ONE')));
        $this->actingAs($theirs)->getJson(self::URL)->assertForbidden();
        $this->postJson("/pizza-place/order-alerts/{$online->id}/accept", ['minutes' => 20])->assertNotFound();
        $this->assertSame(OnlineOrderState::Placed, $this->context()->runAs($this->tenant, fn () => $online->fresh()->state));
    }

    public function test_popup_is_on_every_page_for_shop_staff_only(): void
    {
        $shop = "/grill-house/shops/{$this->shop->id}";
        foreach (['dashboard', 'menu', 'stock', 'settings', 'pos', 'kitchen', 'online-orders'] as $page) {
            $this->actingAs($this->admin)->get("{$shop}/{$page}")->assertOk()->assertSee('id="order-alerts"', false);
        }
        $this->actingAs($this->makeUser(UserRole::Cashier, $this->shop))->get("{$shop}/pos")->assertSee('id="order-alerts"', false);

        foreach ([[UserRole::SuperAdmin, 'dashboard'], [UserRole::Kitchen, 'kitchen'], [UserRole::Driver, 'deliveries']] as [$role, $page]) {
            $user = $this->makeUser($role, $role === UserRole::SuperAdmin ? null : $this->shop);
            $this->actingAs($user)->get("{$shop}/{$page}")->assertOk()->assertDontSee('id="order-alerts"', false);
            $this->getJson(self::URL)->assertForbidden();
        }
    }

    /** Alpine starts over when x-data changes, and then never notices that an order is new. */
    public function test_screens_that_beep_are_not_restarted_by_a_refresh(): void
    {
        $owner = $this->makeUser(UserRole::SuperAdmin);
        foreach (['kitchen', 'online-orders'] as $page) {
            $read = function () use ($owner, $page) {
                preg_match('/x-data="(kitchen\([^"]*)"/', $this->actingAs($owner)->get("/grill-house/shops/{$this->shop->id}/{$page}")->assertOk()->getContent(), $found);

                return $found[1];
            };
            $first = $read();
            $this->travel(5)->seconds();
            $this->assertSame($first, $read());
        }
    }

    public function test_logged_out_screen_is_told_so(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }
}
