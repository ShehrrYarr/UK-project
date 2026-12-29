<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Models\OrderFee;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Refund;
use App\Models\ShopStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\WarehouseStock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Read-only figures for one shop or the whole brand. Dates are local calendar
 * days, both inclusive. Sales use the till's business date; refunds, stock and
 * transfers use the time they happened.
 */
class ReportService
{
    /** @return array<string, string|int> */
    public function sales(string $from, string $to, ?int $shopId = null): array
    {
        $row = $this->orders($from, $to, $shopId)
            ->selectRaw('count(*) as orders, coalesce(sum(total_amount),0) as gross, coalesce(sum(net_amount),0) as net, coalesce(sum(vat_amount),0) as vat, coalesce(sum(discount_amount),0) as discounts, coalesce(sum(fee_amount),0) as fees')
            ->toBase()->first();
        $refund = Refund::whereBetween('created_at', $this->period($from, $to))->when($shopId, $this->inShop($shopId))
            ->selectRaw('coalesce(sum(amount),0) as amount, coalesce(sum(vat_amount),0) as vat')->toBase()->first();

        return [
            'orders' => (int) $row->orders,
            'gross' => bcadd($row->gross, '0', 2),
            'refunds' => bcadd($refund->amount, '0', 2),
            'takings' => bcsub($row->gross, $refund->amount, 2),
            'net' => bcsub($row->net, bcsub($refund->amount, $refund->vat, 2), 2),
            'vat' => bcsub($row->vat, $refund->vat, 2),
            'vat_charged' => bcadd($row->vat, '0', 2),
            'vat_refunded' => bcadd($refund->vat, '0', 2),
            'discounts' => bcadd($row->discounts, '0', 2),
            'fees' => bcadd($row->fees, '0', 2),
            'average' => $row->orders > 0 ? bcdiv($row->gross, (string) $row->orders, 2) : '0.00',
        ];
    }

    /** @return array<string, string> gross takings by ISO date, with empty days filled in */
    public function byDay(string $from, string $to, ?int $shopId = null): array
    {
        $totals = $this->orders($from, $to, $shopId)->groupBy('business_date')
            ->selectRaw('business_date as day, sum(total_amount) as total')->toBase()->pluck('total', 'day');

        $days = [];
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $days[$day->toDateString()] = bcadd($totals[$day->toDateString()] ?? '0', '0', 2);
        }

        return $days;
    }

    /** VAT charged on sales, before refunds. */
    public function vatByRate(string $from, string $to, ?int $shopId = null): Collection
    {
        return $this->vatFor($this->orders($from, $to, $shopId)->select('orders.id'));
    }

    /** @param  Builder<Order>  $ids  a query that selects order ids */
    public function vatFor(Builder $ids): Collection
    {
        $items = $this->of(OrderItem::query(), $ids)->where('type', '!=', 'combo')->groupBy('tax_rate')
            ->selectRaw('tax_rate as rate, sum(net_amount) as net, sum(vat_amount) as vat, sum(line_total) as gross')->toBase()->get();
        $fees = $this->of(OrderFee::query(), $ids)->groupBy('tax_rate')
            ->selectRaw('tax_rate as rate, sum(net_amount) as net, sum(vat_amount) as vat, sum(total_amount) as gross')->toBase()->get();

        return $items->concat($fees)->groupBy('rate')->sortKeysDesc()->map(fn (Collection $rows, string $rate) => (object) [
            'rate' => $rate,
            'net' => $rows->reduce(fn ($sum, $row) => bcadd($sum, $row->net, 2), '0'),
            'vat' => $rows->reduce(fn ($sum, $row) => bcadd($sum, $row->vat, 2), '0'),
            'gross' => $rows->reduce(fn ($sum, $row) => bcadd($sum, $row->gross, 2), '0'),
        ])->values();
    }

    public function byShop(string $from, string $to): Collection
    {
        return $this->orders($from, $to)->join('shops', 'shops.id', '=', 'orders.shop_id')->groupBy('shops.id', 'shops.name')
            ->selectRaw('shops.name, count(*) as orders, sum(orders.total_amount) as gross, sum(orders.vat_amount) as vat')
            ->orderByDesc('gross')->toBase()->get();
    }

    /** Where the orders were made: the till, a kiosk or online. */
    public function bySource(string $from, string $to, ?int $shopId = null): Collection
    {
        return $this->orders($from, $to, $shopId)->groupBy('order_source')
            ->selectRaw('order_source as source, count(*) as orders, sum(total_amount) as gross')->orderByDesc('gross')->toBase()->get()
            ->each(fn (object $row) => $row->name = OrderSource::from($row->source)->label());
    }

    public function payments(string $from, string $to, ?int $shopId = null): Collection
    {
        return $this->of(Payment::query(), $this->orders($from, $to, $shopId)->select('orders.id'))->groupBy('method')
            ->selectRaw('method, count(*) as count, sum(amount) as total')->orderBy('method')->toBase()->get();
    }

    /**
     * Tips for the shop's own drivers on orders that were delivered. A courier gets its tip from the courier company.
     *
     * @param  array{0: mixed, 1: mixed}  $period  exact times
     */
    public function tips(array $period, ?int $shopId = null): Collection
    {
        return OnlineOrder::whereBetween('delivered_at', $period)->when($shopId, $this->inShop($shopId))
            ->whereNull('courier')->where('payment_state', 'captured')->where('tip_refunded', false)->where('tip_amount', '>', 0)
            ->leftJoin('users', 'users.id', '=', 'online_orders.driver_id')->groupBy('users.id', 'users.name')
            ->selectRaw("coalesce(users.name, 'No driver recorded') as name, count(*) as orders, sum(tip_amount) as total")->orderBy('name')->toBase()->get();
    }

    /** The same for whole days. */
    public function tipsByDay(string $from, string $to, ?int $shopId = null): Collection
    {
        return $this->tips($this->period($from, $to), $shopId);
    }

    public function topItems(string $from, string $to, ?int $shopId = null, int $limit = 10): Collection
    {
        return $this->of(OrderItem::query(), $this->orders($from, $to, $shopId)->select('orders.id'))->whereNull('parent_id')
            ->groupBy('item_name')->selectRaw('item_name, sum(quantity) as quantity, sum(line_total) as gross')
            ->orderByDesc('gross')->limit($limit)->toBase()->get();
    }

    public function purchasesBySupplier(string $from, string $to): Collection
    {
        return Purchase::where('status', PurchaseStatus::Received)->whereBetween('purchase_date', [$from, $to])
            ->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->groupBy('suppliers.name')
            ->selectRaw('suppliers.name, count(*) as count, sum(subtotal) as net, sum(vat_amount) as vat, sum(total_amount) as total')
            ->orderByDesc('total')->toBase()->get();
    }

    /** Net cost value of movements, always shown as a positive figure. */
    public function movementValue(StockMovementType $type, string $from, string $to, ?int $shopId = null): Collection
    {
        return StockMovement::where('stock_movements.type', $type)->whereBetween('stock_movements.created_at', $this->period($from, $to))
            ->when($shopId, $this->inShop($shopId, 'stock_movements.'))
            ->join('ingredients', 'ingredients.id', '=', 'stock_movements.ingredient_id')
            ->groupBy('ingredients.name', 'ingredients.unit')
            ->selectRaw('ingredients.name, ingredients.unit, abs(sum(quantity_change)) as quantity, abs(sum(quantity_change * unit_cost)) as value')
            ->orderByDesc('value')->toBase()->get();
    }

    public function transfersByShop(string $from, string $to): Collection
    {
        return StockTransfer::whereBetween('stock_transfers.created_at', $this->period($from, $to))
            ->join('shops', 'shops.id', '=', 'stock_transfers.shop_id')->groupBy('shops.name', 'stock_transfers.status')
            ->selectRaw('shops.name, stock_transfers.status, count(*) as count')->orderBy('shops.name')->toBase()->get();
    }

    /** @return EloquentCollection<int, ShopStock> */
    public function lowShopStock(?int $shopId = null, int $limit = 50): EloquentCollection
    {
        return ShopStock::with(['ingredient', 'shop'])->when($shopId, $this->inShop($shopId))
            ->whereHas('ingredient', fn (Builder $q) => $q->where('is_active', true)
                ->whereRaw('shop_stocks.quantity <= coalesce(shop_stocks.low_stock_threshold, ingredients.low_stock_threshold)'))
            ->orderBy('quantity')->limit($limit)->get();
    }

    /** @return EloquentCollection<int, WarehouseStock> */
    public function lowWarehouseStock(int $limit = 50): EloquentCollection
    {
        return WarehouseStock::with('ingredient')
            ->whereHas('ingredient', fn (Builder $q) => $q->where('is_active', true)
                ->whereRaw('warehouse_stocks.quantity <= ingredients.low_stock_threshold'))
            ->orderBy('quantity')->limit($limit)->get();
    }

    /** @return EloquentCollection<int, PurchaseItem> deliveries that expire soon or expired in the last 30 days */
    public function expiring(int $days = 14, int $limit = 50): EloquentCollection
    {
        $today = CarbonImmutable::now(tenant_timezone());

        return PurchaseItem::with(['ingredient', 'purchase'])
            ->whereHas('purchase', fn (Builder $q) => $q->where('status', PurchaseStatus::Received))
            ->whereBetween('expiry_date', [$today->subDays(30)->toDateString(), $today->addDays($days)->toDateString()])
            ->orderBy('expiry_date')->limit($limit)->get();
    }

    /** @return Builder<Order> */
    private function orders(string $from, string $to, ?int $shopId = null): Builder
    {
        return Order::countsAsSale()->whereBetween('business_date', [$from, $to])->when($shopId, $this->inShop($shopId, 'orders.'));
    }

    /**
     * Rows that belong to these orders. Naming the shop as well lets the database go from each order straight to its
     * rows; with the order alone it reads everything the brand ever sold.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $rows
     * @param  Builder<Order>  $ids
     * @return Builder<T>
     */
    private function of(Builder $rows, Builder $ids): Builder
    {
        return $rows->whereIn('order_id', (clone $ids)->whereColumn('orders.shop_id', $rows->qualifyColumn('shop_id')));
    }

    private function inShop(?int $shopId, string $table = ''): Closure
    {
        return fn (Builder $query) => $query->where($table.'shop_id', $shopId);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} UTC bounds of local days */
    private function period(string $from, string $to): array
    {
        $zone = tenant_timezone();

        return [
            CarbonImmutable::parse($from, $zone)->startOfDay()->utc(),
            CarbonImmutable::parse($to, $zone)->endOfDay()->utc(),
        ];
    }
}
