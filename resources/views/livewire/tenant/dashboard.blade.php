<?php

use App\Enums\TransferStatus;
use App\Models\{Order, StockTransfer};
use App\Services\ReportService;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Dashboard')] class extends Component
{
    public function with(ReportService $reports): array
    {
        $today = now(tenant_timezone())->toDateString();
        $weekAgo = now(tenant_timezone())->subDays(6)->toDateString();

        return [
            'today' => $reports->sales($today, $today),
            'days' => $reports->byDay($weekAgo, $today),
            'shops' => $reports->byShop($weekAgo, $today),
            'lowWarehouse' => $reports->lowWarehouseStock(8),
            'lowShops' => $reports->lowShopStock(null, 8),
            'requests' => StockTransfer::with(['shop', 'requester'])->where('status', TransferStatus::Pending)->oldest('id')->limit(8)->get(),
            'expiring' => $reports->expiring(14, 5),
            'review' => Order::whereNotNull('review_reason')->count(),
        ];
    }
}; ?>

<div>
    <x-ui.header title="Dashboard" parent="Head office" />

    <div class="row">
        <x-ui.stat icon="ri-money-pound-circle-line" label="Takings today" :value="money($today['takings'])" :hint="$today['orders'].' orders'" />
        <x-ui.stat icon="ri-percent-line" color="info" label="VAT today" :value="money($today['vat'])" />
        <x-ui.stat icon="ri-truck-line" color="warning" label="Transfers to approve" :value="$requests->count()" />
        <x-ui.stat icon="ri-alarm-warning-line" color="danger" label="Low in the warehouse" :value="$lowWarehouse->count()" />
    </div>
    @if ($review) <div class="alert alert-warning">{{ $review }} {{ Str::plural('sale', $review) }} did not match the menu when synced. Check the Orders page in each shop.</div> @endif

    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header"><h5 class="card-title mb-0">Sales, last 7 days</h5></div>
                <div class="card-body" wire:ignore x-data="chart({ chart: { type: 'area', height: 280 }, pounds: true, stroke: { curve: 'smooth', width: 2 }, series: [{ name: 'Sales', data: @js(array_map('floatval', array_values($days))) }], xaxis: { categories: @js(array_map(fn ($d) => date('d/m', strtotime($d)), array_keys($days))) } })"><div x-ref="chart"></div></div>
            </div>
        </div>
        <div class="col-xl-4">
            <x-ui.table title="By shop, last 7 days" :rows="$shops" empty="No sales yet.">
                <x-slot:head><th>Shop</th><th class="text-end">Orders</th><th class="text-end">Sales</th></x-slot:head>
                @foreach ($shops as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->orders }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-6">
            <x-ui.table title="Transfers to approve" :rows="$requests" empty="Nothing is waiting.">
                <x-slot:head><th>Number</th><th>Shop</th><th>Requested by</th><th></th></x-slot:head>
                @foreach ($requests as $transfer)
                    <tr wire:key="r{{ $transfer->id }}"><td class="fw-medium">{{ $transfer->transfer_no }}</td><td>{{ $transfer->shop->name }}</td><td>{{ $transfer->requester?->name }}</td>
                        <td class="text-end"><x-ui.action icon="ri-eye-line" label="Open" :href="route('tenant.transfer', $transfer->id)" /></td></tr>
                @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-6">
            <x-ui.table title="Low stock in shops" :rows="$lowShops" empty="All shops are well stocked.">
                <x-slot:head><th>Shop</th><th>Ingredient</th><th class="text-end">Left</th></x-slot:head>
                @foreach ($lowShops as $stock) <tr wire:key="l{{ $stock->id }}"><td>{{ $stock->shop->name }}</td><td>{{ $stock->ingredient->name }}</td><td class="text-end text-danger">{{ qty($stock->quantity) }} {{ $stock->ingredient->unit->value }}</td></tr> @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-6">
            <x-ui.table title="Low in the warehouse" :rows="$lowWarehouse" empty="The warehouse is well stocked.">
                <x-slot:head><th>Ingredient</th><th class="text-end">Left</th></x-slot:head>
                @foreach ($lowWarehouse as $stock) <tr wire:key="w{{ $stock->id }}"><td>{{ $stock->ingredient->name }}</td><td class="text-end text-danger">{{ qty($stock->quantity) }} {{ $stock->ingredient->unit->value }}</td></tr> @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-6">
            <x-ui.table title="Near expiry" :rows="$expiring" empty="Nothing is close to its expiry date.">
                <x-slot:head><th>Ingredient</th><th>Batch</th><th>Expires</th></x-slot:head>
                @foreach ($expiring as $item) <tr wire:key="x{{ $item->id }}"><td>{{ $item->ingredient->name }}</td><td>{{ $item->batch_no ?? '-' }}</td><td>{{ $item->expiry_date->format('d/m/Y') }}</td></tr> @endforeach
            </x-ui.table>
        </div>
    </div>
</div>
