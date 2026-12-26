<?php

use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Ingredient, StockMovement, WarehouseStock};
use App\Services\{InventoryService, ReportService};
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Warehouse')] class extends Component
{
    use InteractsWithUi, WithTable;

    #[Url(except: 'stock')]
    public string $tab = 'stock';

    public ?int $counting = null;

    public string $counted = '';

    public string $reason = '';

    public function show(string $tab): void
    {
        $this->tab = $tab;
        $this->resetPage();
    }

    public function with(ReportService $reports): array
    {
        $term = $this->searchTerm();

        return [
            'stocks' => $this->tab === 'stock' ? Ingredient::with('warehouseStock')
                ->when($this->search !== '', fn ($q) => $q->where('name', 'like', $term))->orderBy('name')->paginate(20) : null,
            'movements' => $this->tab === 'history' ? StockMovement::with(['ingredient', 'creator'])->whereNull('shop_id')
                ->when($this->search !== '', fn ($q) => $q->whereHas('ingredient', fn ($q) => $q->where('name', 'like', $term)))
                ->latest('id')->paginate(25) : null,
            'expiring' => $reports->expiring(),
            'value' => (string) WarehouseStock::join('ingredients', 'ingredients.id', '=', 'warehouse_stocks.ingredient_id')
                ->toBase()->selectRaw('coalesce(sum(quantity * cost_per_unit), 0) as value')->value('value'),
            'ingredient' => $this->counting ? Ingredient::find($this->counting) : null,
        ];
    }

    public function count(int $ingredientId): void
    {
        $ingredient = Ingredient::with('warehouseStock')->findOrFail($ingredientId);
        $this->counting = $ingredientId;
        $this->counted = qty($ingredient->warehouseStock?->quantity);
        $this->reason = '';
        $this->openModal('count');
    }

    public function saveCount(InventoryService $inventory): void
    {
        $this->validate([
            'counted' => 'required|numeric|decimal:0,4|min:0|max:99999999',
            'reason' => 'required|string|max:255',
        ], [], ['counted' => 'counted quantity']);
        $change = $inventory->adjustTo(null, Ingredient::findOrFail($this->counting), $this->counted, $this->reason, Auth::guard('web')->user());
        $this->closeModal('count');
        $this->toast($change ? 'Stock corrected.' : 'The count matches, so nothing changed.', $change ? 'success' : 'info');
    }
}; ?>

<div>
    <x-ui.header title="Central warehouse" parent="Stock">
        <a href="{{ route('tenant.purchase', 'new') }}" wire:navigate class="btn btn-light-primary">Buy stock</a>
        <a href="{{ route('tenant.transfer', 'new') }}" wire:navigate class="btn btn-primary">Send to a shop</a>
    </x-ui.header>

    <div class="row">
        <x-ui.stat icon="ri-money-pound-circle-line" label="Stock value (ex VAT)" :value="money($value)" col="col-sm-6 col-xl-4" />
        <x-ui.stat icon="ri-alarm-warning-line" color="warning" label="Deliveries near expiry" :value="$expiring->count()" col="col-sm-6 col-xl-4" />
    </div>

    <ul class="nav nav-pills mb-4 gap-2">
        @foreach (['stock' => 'Stock', 'history' => 'History', 'expiry' => 'Expiry dates'] as $key => $label)
            <li class="nav-item"><button type="button" class="nav-link {{ $tab === $key ? 'active' : '' }}" wire:click="show('{{ $key }}')">{{ $label }}</button></li>
        @endforeach
    </ul>

    @if ($stocks)
        <x-ui.table title="Stock" :rows="$stocks" search="Search ingredients">
            <x-slot:head><th>Ingredient</th><th class="text-end">In stock</th><th class="text-end">Low-stock level</th><th class="text-end">Value</th><th></th><th></th></x-slot:head>
            @foreach ($stocks as $row)
                @php($held = $row->warehouseStock?->quantity ?? '0')
                <tr wire:key="s{{ $row->id }}">
                    <td class="fw-medium">{{ $row->name }}</td>
                    <td class="text-end">{{ qty($held) }} {{ $row->unit->value }}</td>
                    <td class="text-end">{{ qty($row->low_stock_threshold) }}</td>
                    <td class="text-end">{{ money(bcmul($held, $row->cost_per_unit, 6)) }}</td>
                    <td>@if (bccomp($held, $row->low_stock_threshold, 4) <= 0) <x-ui.badge color="danger">Low</x-ui.badge> @endif</td>
                    <td class="text-end"><x-ui.action icon="ri-scales-3-line" label="Correct the count" wire:click="count({{ $row->id }})" /></td>
                </tr>
            @endforeach
        </x-ui.table>
    @elseif ($movements)
        <x-stock.movements :movements="$movements" />
    @else
        <x-ui.table title="Expired or expiring within 14 days" :rows="$expiring" empty="Nothing is close to its expiry date.">
            <x-slot:head><th>Ingredient</th><th>Batch</th><th>Purchase</th><th class="text-end">Quantity bought</th><th>Expires</th></x-slot:head>
            @foreach ($expiring as $item)
                <tr wire:key="e{{ $item->id }}">
                    <td class="fw-medium">{{ $item->ingredient->name }}</td>
                    <td>{{ $item->batch_no ?? '-' }}</td>
                    <td>{{ $item->purchase->reference_no }}</td>
                    <td class="text-end">{{ qty($item->quantity) }} {{ $item->ingredient->unit->value }}</td>
                    <td><x-ui.badge :color="$item->expiry_date->isPast() ? 'danger' : 'warning'">{{ $item->expiry_date->format('d/m/Y') }}</x-ui.badge></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal id="count" :title="'Correct stock: '.($ingredient->name ?? '')" submit="saveCount">
        <x-ui.input label="Counted quantity" model="counted" :suffix="$ingredient?->unit->value ?? ''" inputmode="decimal" required />
        <x-ui.input label="Reason" model="reason" placeholder="Monthly stock count" required />
    </x-ui.modal>
</div>
