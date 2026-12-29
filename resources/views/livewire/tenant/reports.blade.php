<?php

use App\Enums\StockMovementType;
use App\Models\Shop;
use App\Services\ReportService;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Reports')] class extends Component
{
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url(except: '')]
    public string $shop = '';

    public function mount(): void
    {
        $today = now(tenant_timezone());
        $this->from = $this->validDate($this->from) ?? $today->copy()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? $today->toDateString();
    }

    public function with(ReportService $reports): array
    {
        $from = $this->validDate($this->from) ?? now(tenant_timezone())->toDateString();
        $to = max($from, $this->validDate($this->to) ?? $from);
        $shopId = $this->shop !== '' ? Shop::findOrFail((int) $this->shop)->id : null;

        return [
            'shops' => Shop::orderBy('name')->pluck('name', 'id'),
            'sales' => $reports->sales($from, $to, $shopId),
            'vat' => $reports->vatByRate($from, $to, $shopId),
            'byShop' => $reports->byShop($from, $to),
            'bySource' => $reports->bySource($from, $to, $shopId),
            'payments' => $reports->payments($from, $to, $shopId),
            'tips' => $reports->tipsByDay($from, $to, $shopId),
            'top' => $reports->topItems($from, $to, $shopId),
            'purchases' => $reports->purchasesBySupplier($from, $to),
            'wastage' => $reports->movementValue(StockMovementType::Wastage, $from, $to, $shopId),
            'transfers' => $reports->transfersByShop($from, $to),
            'low' => $reports->lowShopStock($shopId),
        ];
    }

    private function validDate(string $date): ?string
    {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);

        return $parsed && $parsed->format('Y-m-d') === $date ? $date : null;
    }
}; ?>

<div>
    <x-ui.header title="Reports" parent="Head office">
        <x-ui.date col="" model="from" live />
        <span class="text-muted">to</span>
        <x-ui.date col="" model="to" live />
        <x-ui.select col="" model="shop" placeholder="All shops" :options="$shops" live aria-label="Shop" />
    </x-ui.header>

    <div class="row">
        <x-ui.stat icon="ri-money-pound-circle-line" label="Sales" :value="money($sales['gross'])" :hint="$sales['orders'].' orders, average '.money($sales['average'])" />
        <x-ui.stat icon="ri-refund-2-line" color="danger" label="Refunds" :value="money($sales['refunds'])" :hint="'Takings '.money($sales['takings'])" />
        <x-ui.stat icon="ri-percent-line" color="info" label="VAT due on sales" :value="money($sales['vat'])" :hint="money($sales['vat_charged']).' charged, '.money($sales['vat_refunded']).' refunded'" />
        <x-ui.stat icon="ri-coupon-3-line" color="warning" label="Discounts" :value="money($sales['discounts'])" :hint="'Service fees '.money($sales['fees'])" />
    </div>

    <div class="row">
        <div class="col-xl-6">
            <x-ui.table title="VAT charged by rate" :rows="$vat" empty="No sales.">
                <x-slot:head><th>Rate</th><th class="text-end">Net</th><th class="text-end">VAT</th><th class="text-end">Gross</th></x-slot:head>
                @foreach ($vat as $row) <tr><td>{{ qty($row->rate) }}%</td><td class="text-end">{{ money($row->net) }}</td><td class="text-end">{{ money($row->vat) }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Sales by shop" :rows="$byShop" empty="No sales.">
                <x-slot:head><th>Shop</th><th class="text-end">Orders</th><th class="text-end">VAT</th><th class="text-end">Sales</th></x-slot:head>
                @foreach ($byShop as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->orders }}</td><td class="text-end">{{ money($row->vat) }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Where people ordered" :rows="$bySource" empty="No sales.">
                <x-slot:head><th>Ordered at</th><th class="text-end">Orders</th><th class="text-end">Average</th><th class="text-end">Sales</th></x-slot:head>
                @foreach ($bySource as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->orders }}</td><td class="text-end">{{ money(bcdiv($row->gross, (string) $row->orders, 2)) }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Payments" :rows="$payments" empty="No payments.">
                <x-slot:head><th>Method</th><th class="text-end">Payments</th><th class="text-end">Total</th></x-slot:head>
                @foreach ($payments as $row) <tr><td>{{ $row->method === 'kiosk' ? 'Card at a kiosk' : ucfirst($row->method) }}</td><td class="text-end">{{ $row->count }}</td><td class="text-end">{{ money($row->total) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Driver tips paid online" :rows="$tips" empty="No tips.">
                <x-slot:head><th>Driver</th><th class="text-end">Deliveries</th><th class="text-end">Tips</th></x-slot:head>
                @foreach ($tips as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->orders }}</td><td class="text-end">{{ money($row->total) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Best sellers" :rows="$top" empty="No sales.">
                <x-slot:head><th>Item</th><th class="text-end">Sold</th><th class="text-end">Sales</th></x-slot:head>
                @foreach ($top as $row) <tr><td>{{ $row->item_name }}</td><td class="text-end">{{ $row->quantity }}</td><td class="text-end">{{ money($row->gross) }}</td></tr> @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-6">
            <x-ui.table title="Purchases by supplier" :rows="$purchases" empty="No purchases received.">
                <x-slot:head><th>Supplier</th><th class="text-end">Orders</th><th class="text-end">Net</th><th class="text-end">VAT</th><th class="text-end">Total</th></x-slot:head>
                @foreach ($purchases as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ $row->count }}</td><td class="text-end">{{ money($row->net) }}</td><td class="text-end">{{ money($row->vat) }}</td><td class="text-end">{{ money($row->total) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Wastage" :rows="$wastage" empty="No wastage recorded.">
                <x-slot:head><th>Ingredient</th><th class="text-end">Quantity</th><th class="text-end">Cost</th></x-slot:head>
                @foreach ($wastage as $row) <tr><td>{{ $row->name }}</td><td class="text-end">{{ qty($row->quantity) }} {{ $row->unit }}</td><td class="text-end">{{ money($row->value) }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Stock transfers" :rows="$transfers" empty="No transfers.">
                <x-slot:head><th>Shop</th><th>Status</th><th class="text-end">Transfers</th></x-slot:head>
                @foreach ($transfers as $row) <tr><td>{{ $row->name }}</td><td>{{ ucfirst($row->status) }}</td><td class="text-end">{{ $row->count }}</td></tr> @endforeach
            </x-ui.table>
            <x-ui.table title="Low stock in shops now" :rows="$low" empty="All shops are well stocked.">
                <x-slot:head><th>Shop</th><th>Ingredient</th><th class="text-end">Left</th></x-slot:head>
                @foreach ($low as $stock) <tr><td>{{ $stock->shop->name }}</td><td>{{ $stock->ingredient->name }}</td><td class="text-end text-danger">{{ qty($stock->quantity) }} {{ $stock->ingredient->unit->value }}</td></tr> @endforeach
            </x-ui.table>
        </div>
    </div>
</div>
