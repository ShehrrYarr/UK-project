<?php

use App\Enums\TransferStatus;
use App\Exceptions\InvalidStockOperation;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Ingredient, StockTransfer};
use App\Services\{InventoryService, TransferService};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Title('Transfers')] class extends Component
{
    use InteractsWithUi, WithPagination;

    public ?int $openId = null;

    /** @var array<int, string> received quantity by transfer item id */
    public array $received = [];

    public string $reason = '';

    public string $notes = '';

    /** @var list<array{ingredient_id: string, quantity: string}> */
    public array $lines = [];

    public function with(): array
    {
        return [
            'transfers' => StockTransfer::with(['requester', 'items'])->orderByRaw("field(status, 'dispatched', 'pending', 'received', 'rejected')")->latest('id')->paginate(20),
            'open' => $this->openId ? StockTransfer::with(['items.ingredient'])->find($this->openId) : null,
            'ingredients' => Ingredient::where('is_active', true)->orderBy('name')->get()->keyBy('id'),
        ];
    }

    public function show(int $id): void
    {
        $transfer = StockTransfer::with('items')->findOrFail($id);
        $this->openId = $id;
        $this->reason = '';
        $this->received = $transfer->items->mapWithKeys(fn ($item) => [$item->id => qty($item->received_quantity ?? $item->quantity)])->all();
        $this->openModal('transfer');
    }

    public function receive(InventoryService $inventory): void
    {
        $this->validate(['received.*' => 'required|numeric|decimal:0,4|min:0'], [], ['received.*' => 'quantity']);
        try {
            $inventory->receiveTransfer(StockTransfer::findOrFail($this->openId), Auth::guard('web')->user(), array_map(strval(...), $this->received));
            $this->closeModal('transfer');
            $this->toast('Delivery received into stock.');
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }

    public function reject(InventoryService $inventory): void
    {
        $this->validate(['reason' => 'required|string|max:255']);
        try {
            $inventory->rejectTransfer(StockTransfer::findOrFail($this->openId), Auth::guard('web')->user(), $this->reason);
            $this->closeModal('transfer');
            $this->toast('Transfer rejected.');
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }

    public function newRequest(): void
    {
        $this->notes = '';
        $this->lines = [['ingredient_id' => '', 'quantity' => '']];
        $this->openModal('request');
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

    public function request(TenantContext $context, TransferService $transfers): void
    {
        $this->validate([
            'notes' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1',
            'lines.*.ingredient_id' => ['required', 'distinct', Rule::exists('ingredients', 'id')->where('tenant_id', $context->tenantId())],
            'lines.*.quantity' => 'required|numeric|decimal:0,4|gt:0|max:99999999',
        ], ['lines.required' => 'Add at least one ingredient.', 'lines.*.ingredient_id.distinct' => 'This ingredient is listed twice.'],
            ['lines.*.ingredient_id' => 'ingredient', 'lines.*.quantity' => 'quantity']);

        $transfer = $transfers->save(null, $context->shop(), array_column($this->lines, 'quantity', 'ingredient_id'), $this->notes ?: null, Auth::guard('web')->user());
        $this->closeModal('request');
        $this->toast("{$transfer->transfer_no} sent to head office.");
    }
}; ?>

<div>
    <x-ui.header title="Transfers" parent="Stock">
        <button type="button" class="btn btn-primary" wire:click="newRequest"><i class="ri-add-line me-1"></i>Request stock</button>
    </x-ui.header>

    <x-ui.table title="Deliveries and requests" :rows="$transfers">
        <x-slot:head><th>Number</th><th>Created</th><th>Items</th><th>Notes</th><th>Status</th><th></th></x-slot:head>
        @foreach ($transfers as $transfer)
            <tr wire:key="{{ $transfer->id }}">
                <td class="fw-medium">{{ $transfer->transfer_no }}</td>
                <td>{{ local_time($transfer->created_at) }}{{ $transfer->requester ? ' by '.$transfer->requester->name : '' }}</td>
                <td>{{ $transfer->items->count() }}</td>
                <td class="text-wrap">{{ $transfer->rejection_reason ?? $transfer->notes ?? '-' }}</td>
                <td><x-stock.transfer-status :status="$transfer->status" />
                    @if ($transfer->items->contains(fn ($item) => bccomp($item->shortage(), '0', 4) > 0)) <x-ui.badge color="danger">Shortage</x-ui.badge> @endif</td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm {{ $transfer->status === \App\Enums\TransferStatus::Dispatched ? 'btn-primary' : 'btn-light-primary' }}" wire:click="show({{ $transfer->id }})">{{ $transfer->status === \App\Enums\TransferStatus::Dispatched ? 'Receive' : 'View' }}</button>
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="transfer" size="lg" :title="$open->transfer_no ?? 'Transfer'">
        @if ($open)
            @php($incoming = $open->status === \App\Enums\TransferStatus::Dispatched)
            @if ($incoming) <p class="text-muted">Check the delivery and correct any quantity that arrived short.</p> @endif
            <div class="table-responsive mb-4">
                <table class="table align-middle">
                    <thead><tr><th>Ingredient</th><th class="text-end">{{ $open->status === \App\Enums\TransferStatus::Pending ? 'Requested' : 'Sent' }}</th><th class="text-end" style="width: 200px">Received</th></tr></thead>
                    <tbody>
                        @foreach ($open->items as $item)
                            <tr wire:key="ti{{ $item->id }}">
                                <td>{{ $item->ingredient->name }}</td>
                                <td class="text-end">{{ qty($item->quantity) }} {{ $item->ingredient->unit->value }}</td>
                                <td class="text-end">
                                    @if ($incoming) <x-ui.input col="" model="received.{{ $item->id }}" :suffix="$item->ingredient->unit->value" inputmode="decimal" aria-label="Received {{ $item->ingredient->name }}" />
                                    @else {{ $item->received_quantity === null ? '-' : qty($item->received_quantity) }} @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($incoming) <x-ui.input label="Reason, if rejecting the whole delivery" model="reason" /> @endif
        @endif
        <x-slot:footer>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            @if ($open?->status === \App\Enums\TransferStatus::Dispatched)
                <button type="button" class="btn btn-light-danger" wire:click="reject" wire:loading.attr="disabled">Reject delivery</button>
                <button type="button" class="btn btn-primary" wire:click="receive" wire:loading.attr="disabled">Receive stock</button>
            @endif
        </x-slot:footer>
    </x-ui.modal>

    <x-ui.modal id="request" size="lg" title="Request stock from head office" submit="request" button="Send request">
        @error('lines') <div class="alert alert-danger">{{ $message }}</div> @enderror
        @foreach ($lines as $i => $line)
            <div class="row g-2" wire:key="line{{ $i }}">
                <x-ui.select col="col-6 mb-3" model="lines.{{ $i }}.ingredient_id" :options="$ingredients->pluck('name', 'id')" placeholder="Choose an ingredient..." live aria-label="Ingredient" />
                <x-ui.input col="col-5 mb-3" model="lines.{{ $i }}.quantity" :suffix="$ingredients->get((int) $line['ingredient_id'])?->unit->value ?? '-'" inputmode="decimal" aria-label="Quantity" />
                <div class="col-1"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removeLine({{ $i }})" /></div>
            </div>
        @endforeach
        <button type="button" class="btn btn-sm btn-light-primary mb-4" wire:click="addLine"><i class="ri-add-line me-1"></i>Add ingredient</button>
        <x-ui.input label="Notes" model="notes" />
    </x-ui.modal>
</div>
