<?php

use App\Enums\PurchaseStatus;
use App\Livewire\Concerns\WithTable;
use App\Models\Purchase;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Purchases')] class extends Component
{
    use WithTable;

    #[Url(except: '')]
    public string $status = '';

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        return ['purchases' => Purchase::with('supplier')->withCount('items')
            ->when(PurchaseStatus::tryFrom($this->status), fn ($q, $status) => $q->where('status', $status))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('reference_no', 'like', $this->searchTerm())
                ->orWhereHas('supplier', fn ($q) => $q->where('name', 'like', $this->searchTerm()))))
            ->latest('purchase_date')->latest('id')->paginate(20)];
    }
}; ?>

<div>
    <x-ui.header title="Purchases" parent="Stock">
        <a href="{{ route('tenant.purchase', 'new') }}" wire:navigate class="btn btn-primary"><i class="ri-add-line me-1"></i>New purchase</a>
    </x-ui.header>

    <x-ui.table title="Purchases" :rows="$purchases" search="Search purchases">
        <x-slot:filters>
            <select wire:model.live="status" class="form-select form-select-sm w-auto" aria-label="Status">
                <option value="">All</option><option value="draft">Draft</option><option value="received">Received</option><option value="cancelled">Cancelled</option>
            </select>
        </x-slot:filters>
        <x-slot:head><th>Reference</th><th>Date</th><th>Supplier</th><th>Items</th><th class="text-end">Net</th><th class="text-end">VAT</th><th class="text-end">Total</th><th>Status</th><th></th></x-slot:head>
        @foreach ($purchases as $purchase)
            <tr wire:key="{{ $purchase->id }}">
                <td class="fw-medium">{{ $purchase->reference_no }}</td>
                <td>{{ $purchase->purchase_date->format('d/m/Y') }}</td>
                <td>{{ $purchase->supplier->name }}</td>
                <td>{{ $purchase->items_count }}</td>
                <td class="text-end">{{ money($purchase->subtotal) }}</td>
                <td class="text-end">{{ money($purchase->vat_amount) }}</td>
                <td class="text-end">{{ money($purchase->total_amount) }}</td>
                <td><x-ui.badge :color="['draft' => 'warning', 'received' => 'success', 'cancelled' => 'secondary'][$purchase->status->value]">{{ ucfirst($purchase->status->value) }}</x-ui.badge></td>
                <td class="text-end"><x-ui.action :icon="$purchase->status === \App\Enums\PurchaseStatus::Draft ? 'ri-pencil-line' : 'ri-eye-line'" label="Open" :href="route('tenant.purchase', $purchase->id)" /></td>
            </tr>
        @endforeach
    </x-ui.table>
</div>
