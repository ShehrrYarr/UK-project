<?php

use App\Enums\TransferStatus;
use App\Exceptions\{InsufficientStockException, InvalidStockOperation};
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Ingredient, Shop, StockTransfer};
use App\Services\{InventoryService, TransferService};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Locked, Title};
use Livewire\Volt\Component;

new #[Title('Transfer')] class extends Component
{
    use InteractsWithUi;

    #[Locked]
    public ?int $transferId = null;

    public string $shop_id = '';

    public string $notes = '';

    public string $reason = '';

    /** @var list<array{ingredient_id: string, quantity: string}> */
    public array $lines = [];

    public function mount(string $transfer): void
    {
        if ($transfer === 'new') {
            $this->addLine();

            return;
        }
        $model = StockTransfer::with('items')->findOrFail((int) $transfer);
        $this->transferId = $model->id;
        $this->shop_id = (string) $model->shop_id;
        $this->notes = $model->notes ?? '';
        $this->lines = $model->items->map(fn ($item) => ['ingredient_id' => (string) $item->ingredient_id, 'quantity' => qty($item->quantity)])->all();
    }

    public function with(): array
    {
        $transfer = $this->transferId ? StockTransfer::with(['items.ingredient', 'shop', 'requester', 'sender', 'receiver'])->findOrFail($this->transferId) : null;

        return [
            'transfer' => $transfer,
            'editable' => ! $transfer || $transfer->status === TransferStatus::Pending,
            'shops' => Shop::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'ingredients' => Ingredient::with('warehouseStock')->where('is_active', true)
                ->orWhereIn('id', array_filter(array_column($this->lines, 'ingredient_id')))->orderBy('name')->get()->keyBy('id'),
        ];
    }

    public function addLine(): void
    {
        $this->lines[] = ['ingredient_id' => '', 'quantity' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function save(TransferService $transfers): void
    {
        if ($transfer = $this->store($transfers)) {
            $this->done("{$transfer->transfer_no} saved.");
        }
    }

    public function dispatchStock(TransferService $transfers, InventoryService $inventory): void
    {
        if ($transfer = $this->store($transfers)) {
            try {
                $inventory->dispatchTransfer($transfer, Auth::guard('web')->user());
                $this->done("{$transfer->transfer_no} dispatched.");
            } catch (InsufficientStockException|InvalidStockOperation $e) {
                $this->toast($e->getMessage(), 'error');
            }
        }
    }

    public function reject(InventoryService $inventory): void
    {
        $this->validate(['reason' => 'required|string|max:255']);
        try {
            $inventory->rejectTransfer(StockTransfer::findOrFail($this->transferId), Auth::guard('web')->user(), $this->reason);
            $this->done('Transfer declined.');
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }

    private function done(string $message): void
    {
        session()->flash('toast', $message);
        $this->redirectRoute('tenant.transfers', navigate: true);
    }

    private function store(TransferService $transfers): ?StockTransfer
    {
        $tenantId = app(TenantContext::class)->tenantId();
        $this->validate([
            'shop_id' => ['required', Rule::exists('shops', 'id')->where('tenant_id', $tenantId)],
            'notes' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1',
            'lines.*.ingredient_id' => ['required', 'distinct', Rule::exists('ingredients', 'id')->where('tenant_id', $tenantId)],
            'lines.*.quantity' => 'required|numeric|decimal:0,4|gt:0|max:99999999',
        ], ['lines.required' => 'Add at least one ingredient.', 'lines.*.ingredient_id.distinct' => 'This ingredient is listed twice.'],
            ['shop_id' => 'shop', 'lines.*.ingredient_id' => 'ingredient', 'lines.*.quantity' => 'quantity']);

        try {
            $transfer = $transfers->save(
                $this->transferId ? StockTransfer::findOrFail($this->transferId) : null,
                Shop::findOrFail((int) $this->shop_id),
                array_column($this->lines, 'quantity', 'ingredient_id'),
                $this->notes ?: null,
                Auth::guard('web')->user(),
            );
            $this->transferId = $transfer->id;

            return $transfer;
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');

            return null;
        }
    }
}; ?>

<div>
    <x-ui.header :title="$transfer?->transfer_no ?? 'New transfer'" parent="Transfers">
        <a href="{{ route('tenant.transfers') }}" wire:navigate class="btn btn-light">Back</a>
        @if ($editable)
            @if ($transfer) <button type="button" class="btn btn-light-danger" data-bs-toggle="modal" data-bs-target="#reject">Decline</button> @endif
            <button type="button" class="btn btn-light-primary" wire:click="save" wire:loading.attr="disabled">Save as pending</button>
            <button type="button" class="btn btn-primary" x-on:click="$confirm('This takes the stock out of the warehouse.', () => $wire.dispatchStock(), { button: 'Dispatch', icon: 'question' })">Dispatch</button>
        @endif
    </x-ui.header>

    @if ($editable)
        <div class="card">
            <div class="card-body row">
                <x-ui.select col="col-md-5 mb-4" label="Shop" model="shop_id" :options="$shops" placeholder="Choose..." required />
                <x-ui.input col="col-md-7 mb-4" label="Notes" model="notes" />
            </div>
        </div>
        <x-ui.table title="Ingredients">
            <x-slot:filters><button type="button" class="btn btn-sm btn-light-primary" wire:click="addLine"><i class="ri-add-line me-1"></i>Add ingredient</button></x-slot:filters>
            <x-slot:head><th>Ingredient</th><th>Quantity</th><th>In warehouse</th><th></th></x-slot:head>
            @foreach ($lines as $i => $line)
                @php($chosen = $ingredients->get((int) $line['ingredient_id']))
                <tr wire:key="line-{{ $i }}">
                    <td><x-ui.select col="" model="lines.{{ $i }}.ingredient_id" placeholder="Choose..." :options="$ingredients->pluck('name', 'id')" live aria-label="Ingredient" /></td>
                    <td style="width: 220px"><x-ui.input col="" model="lines.{{ $i }}.quantity" live :suffix="$chosen?->unit->value ?? ' '" inputmode="decimal" aria-label="Quantity" /></td>
                    <td>
                        @if ($chosen)
                            @php($held = $chosen->warehouseStock?->quantity ?? '0')
                            {{ qty($held) }} {{ $chosen->unit->value }}
                            @if (is_numeric($line['quantity']) && (float) $line['quantity'] > (float) $held) <x-ui.badge color="danger">Not enough</x-ui.badge> @endif
                        @else - @endif
                    </td>
                    <td class="text-end"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removeLine({{ $i }})" /></td>
                </tr>
            @endforeach
        </x-ui.table>
        @error('lines') <div class="alert alert-danger">{{ $message }}</div> @enderror
    @else
        <div class="card">
            <div class="card-body d-flex flex-wrap gap-8">
                <div><div class="text-muted fs-12">Shop</div>{{ $transfer->shop->name }}</div>
                <div><div class="text-muted fs-12">Status</div><x-stock.transfer-status :status="$transfer->status" /></div>
                <div><div class="text-muted fs-12">Sent</div>{{ local_time($transfer->dispatched_at) }} {{ $transfer->sender?->name }}</div>
                <div><div class="text-muted fs-12">Received</div>{{ local_time($transfer->received_at) }} {{ $transfer->receiver?->name }}</div>
                @if ($transfer->rejection_reason) <div><div class="text-muted fs-12">Reason</div>{{ $transfer->rejection_reason }}</div> @endif
            </div>
        </div>
        <x-ui.table title="Ingredients" :rows="$transfer->items">
            <x-slot:head><th>Ingredient</th><th class="text-end">Sent</th><th class="text-end">Received</th><th class="text-end">Shortage</th></x-slot:head>
            @foreach ($transfer->items as $item)
                <tr wire:key="i{{ $item->id }}">
                    <td class="fw-medium">{{ $item->ingredient->name }}</td>
                    <td class="text-end">{{ qty($item->quantity) }} {{ $item->ingredient->unit->value }}</td>
                    <td class="text-end">{{ $item->received_quantity === null ? '-' : qty($item->received_quantity) }}</td>
                    <td class="text-end {{ bccomp($item->shortage(), '0', 4) > 0 ? 'text-danger fw-medium' : '' }}">{{ qty($item->shortage()) }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal id="reject" title="Decline this request" submit="reject" button="Decline">
        <x-ui.input label="Reason" model="reason" required />
    </x-ui.modal>
</div>
