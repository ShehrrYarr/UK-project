<?php

namespace Tests\Feature;

use App\Enums\OnlineOrderState;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Services\ReportService;
use App\Support\ShopPulse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\BuildsOnlineShop;
use Tests\TestCase;

/** What keeps the system quick with many brands: small change files, and searches that stay inside an index. */
class ManyBrandsTest extends TestCase
{
    use BuildsOnlineShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnlineShop();
        $this->context()->set($this->tenant, $this->shop);
    }

    private function newOrder(array $changes = []): Order
    {
        return $this->makeOrder($this->shop, [[$this->burger, 1, []]], $changes + ['business_date' => now()->toDateString(), 'payment_status' => PaymentStatus::Paid]);
    }

    private function pulse(?int $shopId = null): string
    {
        return Storage::disk('public')->get(str_replace('/storage/', '', ShopPulse::path($shopId ?? $this->shop->id)));
    }

    public function test_the_change_file_moves_with_the_orders_of_its_own_shop(): void
    {
        $other = $this->context()->runAs($this->tenant, fn () => $this->makeShop('MAN'));
        [$before, $elsewhere] = [$this->pulse(), $this->pulse($other->id)];
        $this->assertSame($before, $this->pulse(), 'Looking must not change it.');

        $order = $this->newOrder();
        $this->assertNotSame($before, $placed = $this->pulse());
        $order->update(['status' => OrderStatus::Preparing]);
        $this->assertNotSame($placed, $this->pulse());
        $this->assertSame($elsewhere, $this->pulse($other->id));
    }

    public function test_the_change_file_waits_until_the_order_is_saved(): void
    {
        $order = $this->newOrder();
        $before = $this->pulse();
        DB::transaction(function () use ($order, $before) {
            $order->update(['status' => OrderStatus::Preparing]);
            $this->assertSame($before, $this->pulse(), 'A screen that looks now would still read the old order.');
        });
        $this->assertNotSame($before, $this->pulse());
    }

    public function test_the_till_lists_unpaid_orders_first_and_then_today(): void
    {
        $old = $this->newOrder(['business_date' => now()->subDays(9)->toDateString(), 'placed_at' => now()->subDays(9)]);
        $unpaid = $this->newOrder(['business_date' => now()->subDays(5)->toDateString(), 'placed_at' => now()->subDays(5), 'payment_status' => PaymentStatus::Unpaid]);
        $dropped = $this->newOrder(['business_date' => now()->subDays(5)->toDateString(), 'placed_at' => now()->subDays(5), 'payment_status' => PaymentStatus::Unpaid, 'status' => OrderStatus::Cancelled]);
        $morning = $this->newOrder(['placed_at' => now()->subHours(3)]);
        $noon = $this->newOrder(['placed_at' => now()]);

        $list = fn (string $search = '') => $this->actingAs($this->admin, 'web')->getJson("/grill-house/shops/{$this->shop->id}/pos/orders?q={$search}")->assertOk()->json('*.order_no');
        $this->assertSame([$unpaid->order_no, $noon->order_no, $morning->order_no], $list());
        $this->assertSame([$old->order_no], $list($old->order_no));
        $this->assertSame([$dropped->order_no], $list($dropped->order_no));
    }

    public function test_reports_count_only_the_chosen_shop_and_days(): void
    {
        $this->newOrder();
        $this->newOrder(['business_date' => now()->subDays(40)->toDateString()]);
        $reports = app(ReportService::class);
        $today = now()->toDateString();
        $total = $reports->sales($today, $today)['gross'];
        $this->assertSame($total, $reports->vatByRate($today, $today)->reduce(fn ($sum, $row) => bcadd($sum, $row->gross, 2), '0'));
        $this->assertSame($total, bcadd($reports->topItems($today, $today, $this->shop->id)->sum('gross'), '0', 2));
        $this->context()->set($this->tenant);
        $this->assertSame($total, bcadd($reports->topItems($today, $today)->sum('gross'), '0', 2));
    }

    public function test_an_order_nobody_finished_leaves_the_live_screens_after_three_days(): void
    {
        $online = $this->acceptedDelivery();
        $online->update(['due_at' => now()->subDays(2)]);
        $this->assertTrue(OnlineOrder::inProgress()->whereKey($online->id)->exists());
        $online->update(['due_at' => now()->subDays(4)]);
        $this->assertFalse(OnlineOrder::inProgress()->whereKey($online->id)->exists());
        $this->assertSame(OnlineOrderState::Accepted, $online->refresh()->state);
    }
}
