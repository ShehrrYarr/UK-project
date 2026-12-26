<?php

use App\Enums\TransferStatus;
use App\Livewire\Concerns\WithTable;
use App\Models\{Shop, StockTransfer};
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Transfers')] class extends Component
{
    use WithTable;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $shop = '';

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'shop'], true)) {
            $this->resetPage();
        }
    }

    public function with(): array
    {
        return [
            'transfers' => StockTransfer::with(['shop', 'requester', 'items'])
                ->when(TransferStatus::tryFrom($this->status), fn ($q, $status) => $q->where('status', $status))
                ->when($this->shop !== '', fn ($q) => $q->where('shop_id', (int) $this->shop))
                ->when($this->search !== '', fn ($q) => $q->where('transfer_no', 'like', $this->searchTerm()))
                ->latest('id')->paginate(20),
            'shops' => Shop::orderBy('name')->pluck('name', 'id'),
        ];
    }
}; ?>

<div>
    <x-ui.header title="Transfers to shops" parent="Stock">
        <a href="{{ route('tenant.transfer', 'new') }}" wire:navigate class="btn btn-primary"><i class="ri-add-line me-1"></i>New transfer</a>
    </x-ui.header>

    <x-ui.table title="Transfers" :rows="$transfers" search="Transfer number">
        <x-slot:filters>
            <select wire:model.live="shop" class="form-select form-select-sm w-auto" aria-label="Shop">
                <option value="">All shops</option>
                @foreach ($shops as $id => $name) <option value="{{ $id }}">{{ $name }}</option> @endforeach
            </select>
            <select wire:model.live="status" class="form-select form-select-sm w-auto" aria-label="Status">
                <option value="">Any status</option>
                @foreach (\App\Enums\TransferStatus::cases() as $case) <option value="{{ $case->value }}">{{ ucfirst($case->value) }}</option> @endforeach
            </select>
        </x-slot:filters>
        <x-slot:head><th>Number</th><th>Shop</th><th>Created</th><th>By</th><th>Items</th><th>Status</th><th></th></x-slot:head>
        @foreach ($transfers as $transfer)
            <tr wire:key="{{ $transfer->id }}">
                <td class="fw-medium">{{ $transfer->transfer_no }}</td>
                <td>{{ $transfer->shop->name }}</td>
                <td>{{ local_time($transfer->created_at) }}</td>
                <td>{{ $transfer->requester?->name ?? '-' }}</td>
                <td>{{ $transfer->items->count() }}</td>
                <td>
                    <x-stock.transfer-status :status="$transfer->status" />
                    @if ($transfer->items->contains(fn ($item) => bccomp($item->shortage(), '0', 4) > 0)) <x-ui.badge color="danger">Shortage</x-ui.badge> @endif
                </td>
                <td class="text-end"><x-ui.action icon="ri-eye-line" label="Open" :href="route('tenant.transfer', $transfer->id)" /></td>
            </tr>
        @endforeach
    </x-ui.table>
</div>
