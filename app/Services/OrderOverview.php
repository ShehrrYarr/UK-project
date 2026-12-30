<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\OnlineOrder;
use App\Models\Order;
use App\Support\Decimal;
use App\Support\Receipt;
use Illuminate\Database\Eloquent\Builder;

/** All orders of a shop as a table with filters and pages, for the till app. Call it with the shop set. */
class OrderOverview
{
    private const SOURCES = ['till', 'website', 'app', 'kiosk'];

    private const SERVICES = ['eat_in', 'takeaway', 'pickup', 'delivery'];

    private const STATUSES = ['waiting', 'new', 'preparing', 'ready', 'out', 'done', 'cancelled'];

    /** From here on the newest orders are read first until the page is full, instead of sorting everything that matches. */
    private const MANY = 2000;

    /** @return array<string, string> */
    public static function rules(): array
    {
        $in = fn (array $values) => 'nullable|in:'.implode(',', $values);

        return [
            'page' => 'nullable|integer|min:1|max:1000000', 'per_page' => 'nullable|in:10,20,50', 'sort' => 'nullable|in:desc,asc', 'q' => 'nullable|string|max:30',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'staff' => 'nullable|integer',
            'payment' => $in(array_column(PaymentStatus::cases(), 'value')), 'method' => $in(array_column(PaymentMethod::cases(), 'value')),
            'source' => $in(self::SOURCES), 'service' => $in(self::SERVICES), 'status' => $in(self::STATUSES),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters  validated with rules()
     * @return array<string, mixed>
     */
    public function page(array $filters): array
    {
        $size = (int) ($filters['per_page'] ?? 10);
        $sort = $filters['sort'] ?? 'desc';
        $total = $this->filtered($filters)->count();
        $pages = max(1, (int) ceil($total / $size));
        $page = min((int) ($filters['page'] ?? 1), $pages);
        // Everything about an order is read for the shown page only; a shop can have years of them.
        $orders = $this->filtered($filters)->with(['items', 'fees', 'payments', 'refunds.creator', 'creator', 'shop', 'tenant', 'online'])
            ->when($total > self::MANY, fn (Builder $query) => $query->forceIndex('orders_shop_id_placed_at_index'))
            ->orderBy('placed_at', $sort)->orderBy('id', $sort)->forPage($page, $size)->get();

        return [
            'page' => $page, 'pages' => $pages, 'total' => $total,
            'unpaid' => $this->unpaid(Order::query())->count(),
            'orders' => $orders->map($this->describe(...))->all(),
        ];
    }

    /** @param  array<string, mixed>  $filters */
    private function filtered(array $filters): Builder
    {
        $has = fn (string $name) => ($filters[$name] ?? null) !== null;

        return Order::query()
            ->when($has('q'), fn (Builder $query) => $query->where('order_no', 'like', '%'.addcslashes($filters['q'], '%_\\').'%'))
            ->when($has('from'), fn (Builder $query) => $query->where('business_date', '>=', $filters['from']))
            ->when($has('to'), fn (Builder $query) => $query->where('business_date', '<=', $filters['to']))
            ->when($has('staff'), fn (Builder $query) => $query->where('created_by', $filters['staff']))
            ->when($has('payment'), fn (Builder $query) => $filters['payment'] === PaymentStatus::Unpaid->value ? $this->unpaid($query) : $query->where('payment_status', $filters['payment']))
            ->when($has('method'), fn (Builder $query) => $query->whereHas('payments', fn (Builder $q) => $q->where('method', $filters['method'])))
            ->when($has('source'), fn (Builder $query) => match ($filters['source']) {
                'till' => $query->where('order_source', OrderSource::Pos),
                'kiosk' => $query->where('order_source', OrderSource::Kiosk),
                'website' => $query->whereHas('online', fn (Builder $q) => $q->where('placed_with', OnlineOrder::WITH_WEBSITE)),
                'app' => $query->whereHas('online', fn (Builder $q) => $q->where('placed_with', OnlineOrder::WITH_APP)),
            })
            ->when($has('service'), fn (Builder $query) => match ($filters['service']) {
                'delivery' => $query->where('order_source', OrderSource::Delivery),
                'pickup' => $query->where('order_source', OrderSource::Online),
                'eat_in' => $query->where('order_type', OrderType::EatIn),
                'takeaway' => $query->where('order_type', OrderType::Takeaway)->whereIn('order_source', [OrderSource::Pos, OrderSource::Kiosk]),
            })
            ->when($has('status'), fn (Builder $query) => match ($filters['status']) {
                'new' => $query->where('status', OrderStatus::Pending),
                'out' => $query->whereIn('id', $this->onTheirWay()),
                'done' => $query->where('status', OrderStatus::Completed)->whereNotIn('id', $this->onTheirWay()),
                default => $query->where('status', $filters['status']),
            });
    }

    private function unpaid(Builder $query): Builder
    {
        return $query->where('payment_status', PaymentStatus::Unpaid)->where('status', '!=', OrderStatus::Cancelled);
    }

    /**
     * The same rule as OnlineOrder::isOnItsWay(). These are a few days' deliveries at most, so looking them up first
     * is much quicker than asking about every order.
     *
     * @return list<int>
     */
    private function onTheirWay(): array
    {
        return Order::whereIn('id', OnlineOrder::notDelivered()->pluck('order_id'))
            ->where('status', OrderStatus::Completed)->where('payment_status', '!=', PaymentStatus::Refunded)->pluck('id')->all();
    }

    /** @return array<string, mixed> */
    private function describe(Order $order): array
    {
        $online = $order->online?->setRelation('order', $order);
        $pence = fn (?string $amount) => Decimal::toPence($amount ?? '0');

        return [
            'id' => $order->id, 'order_no' => $order->order_no,
            'date' => local_time($order->placed_at, 'Y-m-d'), 'time' => local_time($order->placed_at, 'H:i:s'),
            'source' => match ($order->order_source) {
                OrderSource::Pos => 'till',
                OrderSource::Kiosk => 'kiosk',
                default => [OnlineOrder::WITH_WEBSITE => 'website', OnlineOrder::WITH_APP => 'app'][$online?->placed_with] ?? 'online',
            },
            'service' => match (true) {
                $order->order_source === OrderSource::Delivery => 'delivery',
                $order->order_source === OrderSource::Online => 'pickup',
                default => $order->order_type->value,
            },
            'status' => match (true) {
                $order->status === OrderStatus::Pending => 'new',
                $order->status === OrderStatus::Completed => $online?->isOnItsWay() ? 'out' : 'done',
                default => $order->status->value,
            },
            'staff' => $order->creator?->name,
            'payment_status' => $order->payment_status->value,
            'methods' => $order->payments->map(fn ($payment) => $payment->method->value)->unique()->values()->all(),
            'total' => $pence($order->total_amount), 'refunded' => $order->refunds->sum(fn ($refund) => $pence($refund->amount)), 'tip' => $pence($online?->tip_amount),
            'receipt' => Receipt::for($order),
        ];
    }
}
