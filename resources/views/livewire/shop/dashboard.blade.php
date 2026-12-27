<?php

use App\Enums\{OrderStatus, TransferStatus};
use App\Models\{Order, Shift, StockTransfer};
use App\Services\ReportService;
use App\Tenancy\TenantContext;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Shop dashboard')] class extends Component
{
    public function with(TenantContext $context, ReportService $reports): array
    {
        $shopId = $context->shopId();
        $today = now(tenant_timezone())->toDateString();
        $weekAgo = now(tenant_timezone())->subDays(6)->toDateString();

        return [
            'today' => $reports->sales($today, $today, $shopId),
            'days' => $reports->byDay($weekAgo, $today, $shopId),
            'top' => $reports->topItems($weekAgo, $today, $shopId, 6),
            'low' => $reports->lowShopStock($shopId, 8),
            'active' => Order::whereIn('status', [OrderStatus::Pending, OrderStatus::Preparing, OrderStatus::Ready])->count(),
            'shifts' => Shift::with(['till', 'opener'])->where('status', 'open')->get(),
            'incoming' => StockTransfer::with('items')->where('status', TransferStatus::Dispatched)->oldest('id')->get(),
            'review' => Order::whereNotNull('review_reason')->count(),
        ];
    }
}; ?>

<div>
    <x-ui.header title="Dashboard" parent="Shop">
        <a href="{{ route('shop.pos') }}" class="btn btn-primary"><i class="ri-computer-line me-1"></i>Open the POS</a>
    </x-ui.header>

    @if ($incoming->isNotEmpty())
        <div class="alert alert-info hstack justify-content-between flex-wrap gap-2">
            <span><i class="ri-truck-line me-2"></i>{{ $incoming->count() }} {{ Str::plural('delivery', $incoming->count()) }} on the way: {{ $incoming->pluck('transfer_no')->join(', ') }}</span>
            <a href="{{ route('shop.transfers') }}" wire:navigate class="btn btn-sm btn-info">Receive stock</a>
        </div>
    @endif
    @if ($review)
        <div class="alert alert-warning">{{ $review }} {{ Str::plural('sale', $review) }} did not match the menu when synced. <a href="{{ route('shop.orders', ['review' => 1]) }}" wire:navigate class="alert-link">Check them</a></div>
    @endif

    <div class="row">
        <x-ui.stat icon="ri-money-pound-circle-line" label="Takings today" :value="money($today['takings'])" :hint="$today['orders'].' orders'" />
        <x-ui.stat icon="ri-shopping-bag-3-line" color="info" label="Average order" :value="money($today['average'])" />
        <x-ui.stat icon="ri-restaurant-line" color="warning" label="Orders in progress" :value="$active" />
        <x-ui.stat icon="ri-alarm-warning-line" color="danger" label="Low ingredients" :value="$low->count()" />
    </div>
    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Sales, last 7 days</h5></div>
                <div class="card-body" wire:ignore x-data="chart({ chart: { type: 'bar', height: 280 }, pounds: true, plotOptions: { bar: { columnWidth: '40%', borderRadius: 4 } }, series: [{ name: 'Sales', data: @js(array_map('floatval', array_values($days))) }], xaxis: { categories: @js(array_map(fn ($d) => date('d/m', strtotime($d)), array_keys($days))) } })"><div x-ref="chart"></div></div>
            </div>
            <x-ui.table title="Low stock" :rows="$low" empty="Everything is well stocked.">
                <x-slot:head><th>Ingredient</th><th class="text-end">Left</th></x-slot:head>
                @foreach ($low as $stock) <tr wire:key="l{{ $stock->id }}"><td>{{ $stock->ingredient->name }}</td><td class="text-end text-danger">{{ qty($stock->quantity) }} {{ $stock->ingredient->unit->value }}</td></tr> @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-4">
            <x-ui.table title="Best sellers, last 7 days" :rows="$top" empty="No sales yet.">
                <x-slot:head><th>Item</th><th class="text-end">Sold</th><th class="text-end">Sales</th></x-slot:head>
                @foreach ($top as $row) <tr><td>{{ $row->item_name }}</td><td class="text-end">{{ $row->quantity }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Open shifts" :rows="$shifts" empty="No till is open.">
                <x-slot:head><th>Till</th><th>Opened</th></x-slot:head>
                @foreach ($shifts as $shift) <tr wire:key="s{{ $shift->id }}"><td class="fw-medium">{{ $shift->till->name }}</td><td>{{ local_time($shift->opened_at, 'd/m H:i') }} by {{ $shift->opener->name }}</td></tr> @endforeach
            </x-ui.table>
        </div>
    </div>
</div>
