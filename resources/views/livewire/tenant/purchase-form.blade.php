<?php

use App\Enums\PurchaseStatus;
use App\Exceptions\InvalidStockOperation;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Ingredient, Purchase, Supplier};
use App\Services\{InventoryService, PurchaseService};
use App\Support\Decimal;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Locked, Title};
use Livewire\Volt\Component;

new #[Title('Purchase')] class extends Component
{
    use InteractsWithUi;

    #[Locked]
    public ?int $purchaseId = null;

    public string $supplier_id = '';

    public string $purchase_date = '';

    public string $notes = '';

    /** @var list<array<string, mixed>> */
    public array $lines = [];

    public function mount(string $purchase): void
    {
        if ($purchase === 'new') {
            $this->purchase_date = now(tenant_timezone())->toDateString();
            $this->addLine();

            return;
        }
        $model = Purchase::with('items.ingredient.packs')->findOrFail((int) $purchase);
        $this->purchaseId = $model->id;
        $this->supplier_id = (string) $model->supplier_id;
        $this->purchase_date = $model->purchase_date->toDateString();
        $this->notes = $model->notes ?? '';
        $this->lines = $model->items->map(fn ($item) => [
            'ingredient_id' => (string) $item->ingredient_id,
            'pack_id' => (string) ($item->ingredient->packs->firstWhere('name', $item->pack_name)?->id ?? ''),
            'pack_quantity' => qty($item->pack_quantity),
            'pack_cost' => qty($item->pack_cost),
            'vat_rate' => qty($item->vat_rate),
            'batch_no' => $item->batch_no ?? '',
            'expiry_date' => $item->expiry_date?->toDateString() ?? '',
        ])->all();
    }

    public function with(): array
    {
        $purchase = $this->purchaseId ? Purchase::with(['items.ingredient', 'supplier'])->findOrFail($this->purchaseId) : null;
        $ingredients = Ingredient::with('packs')->where('is_active', true)->orWhereIn('id', array_filter(array_column($this->lines, 'ingredient_id')))->orderBy('name')->get()->keyBy('id');

        return [
            'purchase' => $purchase,
            'editable' => ! $purchase || $purchase->status === PurchaseStatus::Draft,
            'suppliers' => Supplier::where('is_active', true)->orWhere('id', $this->supplier_id ?: 0)->orderBy('name')->pluck('name', 'id'),
            'ingredients' => $ingredients,
            'totals' => $this->totals(),
        ];
    }

    public function addLine(): void
    {
        $this->lines[] = ['ingredient_id' => '', 'pack_id' => '', 'pack_quantity' => '1', 'pack_cost' => '', 'vat_rate' => '0', 'batch_no' => '', 'expiry_date' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function updatedLines(mixed $value, string $key): void
    {
        [$index, $field] = explode('.', $key) + [1 => ''];
        if ($field === 'ingredient_id') {
            $this->lines[$index]['pack_id'] = (string) (Ingredient::with('packs')->find((int) $value)?->packs->first()?->id ?? '');
        }
    }

    public function save(PurchaseService $purchases): void
    {
        if ($purchase = $this->store($purchases)) {
            session()->flash('toast', "{$purchase->reference_no} saved as a draft.");
            $this->redirectRoute('tenant.purchases', navigate: true);
        }
    }

    public function receive(PurchaseService $purchases, InventoryService $inventory): void
    {
        if ($purchase = $this->store($purchases)) {
            try {
                $inventory->receivePurchase($purchase, Auth::guard('web')->user());
            } catch (InvalidStockOperation $e) {
                $this->toast($e->getMessage(), 'error');

                return;
            }
            session()->flash('toast', "{$purchase->reference_no} received into the warehouse.");
            $this->redirectRoute('tenant.purchases', navigate: true);
        }
    }

    public function cancel(PurchaseService $purchases): void
    {
        try {
            $purchases->cancel(Purchase::findOrFail($this->purchaseId));
            session()->flash('toast', 'Purchase cancelled.');
            $this->redirectRoute('tenant.purchases', navigate: true);
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }

    private function store(PurchaseService $purchases): ?Purchase
    {
        $tenantId = app(TenantContext::class)->tenantId();
        $this->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tenantId)],
            'purchase_date' => 'required|date_format:Y-m-d',
            'notes' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1',
            'lines.*.ingredient_id' => ['required', Rule::exists('ingredients', 'id')->where('tenant_id', $tenantId)],
            'lines.*.pack_id' => ['nullable', Rule::exists('ingredient_packs', 'id')->where('tenant_id', $tenantId)],
            'lines.*.pack_quantity' => 'required|numeric|decimal:0,4|gt:0|max:9999999',
            'lines.*.pack_cost' => 'required|numeric|decimal:0,4|min:0|max:999999',
            'lines.*.vat_rate' => 'required|numeric|decimal:0,2|min:0|max:100',
            'lines.*.batch_no' => 'nullable|string|max:50',
            'lines.*.expiry_date' => 'nullable|date_format:Y-m-d',
        ], ['lines.required' => 'Add at least one item.'], [
            'supplier_id' => 'supplier', 'purchase_date' => 'date', 'lines.*.ingredient_id' => 'ingredient',
            'lines.*.pack_quantity' => 'quantity', 'lines.*.pack_cost' => 'cost', 'lines.*.vat_rate' => 'VAT',
        ]);

        try {
            $purchase = $purchases->saveDraft(
                $this->purchaseId ? Purchase::findOrFail($this->purchaseId) : null,
                ['supplier_id' => (int) $this->supplier_id, 'purchase_date' => $this->purchase_date, 'notes' => $this->notes ?: null],
                array_map(fn (array $line) => ['ingredient_id' => (int) $line['ingredient_id'], 'pack_id' => $line['pack_id'] ? (int) $line['pack_id'] : null] + $line, $this->lines),
                Auth::guard('web')->user(),
            );
            $this->purchaseId = $purchase->id;

            return $purchase;
        } catch (InvalidStockOperation $e) {
            $this->toast($e->getMessage(), 'error');

            return null;
        }
    }

    /** @return array{net: string, vat: string, total: string} */
    private function totals(): array
    {
        $net = $vat = 0;
        foreach ($this->lines as $line) {
            if (! preg_match('/^\d+(\.\d+)?$/', $line['pack_quantity']) || ! preg_match('/^\d+(\.\d+)?$/', $line['pack_cost'])) {
                continue;
            }
            $total = Decimal::toPence(bcmul($line['pack_quantity'], $line['pack_cost'], 10));
            $net += $total;
            $vat += preg_match('/^\d+(\.\d+)?$/', $line['vat_rate']) ? (int) Decimal::round(bcdiv(bcmul((string) $total, $line['vat_rate'], 10), '100', 10), 0) : 0;
        }

        return ['net' => Decimal::fromPence($net), 'vat' => Decimal::fromPence($vat), 'total' => Decimal::fromPence($net + $vat)];
    }
}; ?>

<div>
    <x-ui.header :title="$purchase?->reference_no ?? 'New purchase'" parent="Purchases">
        <a href="{{ route('tenant.purchases') }}" wire:navigate class="btn btn-light">Back</a>
        @if ($editable)
            @if ($purchase)
                <button type="button" class="btn btn-light-danger" x-on:click="$confirm('Cancel this purchase?', () => $wire.cancel(), { button: 'Cancel purchase' })">Cancel purchase</button>
            @endif
            <button type="button" class="btn btn-light-primary" wire:click="save" wire:loading.attr="disabled">Save draft</button>
            <button type="button" class="btn btn-primary" x-on:click="$confirm('This adds the items to the warehouse and cannot be edited afterwards.', () => $wire.receive(), { button: 'Receive stock', icon: 'question' })">Receive stock</button>
        @endif
    </x-ui.header>

    @if ($editable)
        <div class="card">
            <div class="card-body row">
                <x-ui.choices col="col-md-5 mb-4" label="Supplier" model="supplier_id" :options="$suppliers" required />
                <x-ui.date col="col-md-3 mb-4" label="Date" model="purchase_date" required />
                <x-ui.input col="col-md-4 mb-4" label="Notes" model="notes" placeholder="Supplier invoice number" />
            </div>
        </div>

        <x-ui.table title="Items (costs exclude VAT)">
            <x-slot:filters><button type="button" class="btn btn-sm btn-light-primary" wire:click="addLine"><i class="ri-add-line me-1"></i>Add item</button></x-slot:filters>
            <x-slot:head><th style="min-width: 200px">Ingredient</th><th style="min-width: 150px">Bought as</th><th>Quantity</th><th>Cost each</th><th>VAT %</th><th>Batch</th><th>Expires</th><th></th></x-slot:head>
            @foreach ($lines as $i => $line)
                @php($chosen = $ingredients->get((int) $line['ingredient_id']))
                <tr wire:key="line-{{ $i }}">
                    <td><x-ui.select col="" model="lines.{{ $i }}.ingredient_id" placeholder="Choose..." :options="$ingredients->pluck('name', 'id')" live aria-label="Ingredient" /></td>
                    <td><x-ui.select col="" model="lines.{{ $i }}.pack_id" :placeholder="$chosen ? 'Single '.$chosen->unit->value : '-'" :options="$chosen?->packs->pluck('name', 'id') ?? []" live aria-label="Pack" /></td>
                    <td style="width: 110px"><x-ui.input col="" model="lines.{{ $i }}.pack_quantity" live inputmode="decimal" aria-label="Quantity" /></td>
                    <td style="width: 140px"><x-ui.input col="" model="lines.{{ $i }}.pack_cost" live prefix="£" inputmode="decimal" aria-label="Cost each" /></td>
                    <td style="width: 90px"><x-ui.input col="" model="lines.{{ $i }}.vat_rate" live inputmode="decimal" aria-label="VAT" /></td>
                    <td style="width: 120px"><x-ui.input col="" model="lines.{{ $i }}.batch_no" aria-label="Batch" /></td>
                    <td style="width: 140px"><x-ui.date col="" model="lines.{{ $i }}.expiry_date" /></td>
                    <td><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removeLine({{ $i }})" /></td>
                </tr>
            @endforeach
        </x-ui.table>
        @error('lines') <div class="alert alert-danger">{{ $message }}</div> @enderror
    @else
        <x-ui.table :title="$purchase->supplier->name.', '.$purchase->purchase_date->format('d/m/Y')" :rows="$purchase->items">
            <x-slot:head><th>Ingredient</th><th>Bought as</th><th class="text-end">Quantity added</th><th class="text-end">Cost each</th><th class="text-end">VAT %</th><th class="text-end">Net</th><th>Batch</th><th>Expires</th></x-slot:head>
            @foreach ($purchase->items as $item)
                <tr wire:key="i{{ $item->id }}">
                    <td class="fw-medium">{{ $item->ingredient->name }}</td>
                    <td>{{ qty($item->pack_quantity) }} x {{ $item->pack_name ?? $item->ingredient->unit->value }}</td>
                    <td class="text-end">{{ qty($item->quantity) }} {{ $item->ingredient->unit->value }}</td>
                    <td class="text-end">£{{ qty($item->pack_cost) }}</td>
                    <td class="text-end">{{ qty($item->vat_rate) }}</td>
                    <td class="text-end">{{ money($item->line_total) }}</td>
                    <td>{{ $item->batch_no ?? '-' }}</td>
                    <td>{{ $item->expiry_date?->format('d/m/Y') ?? '-' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
        @if ($purchase->notes) <p class="text-muted">Notes: {{ $purchase->notes }}</p> @endif
    @endif

    <div class="card ms-auto" style="max-width: 340px">
        <div class="card-body">
            <div class="hstack justify-content-between mb-2"><span class="text-muted">Net</span><span>{{ money($totals['net']) }}</span></div>
            <div class="hstack justify-content-between mb-2"><span class="text-muted">VAT</span><span>{{ money($totals['vat']) }}</span></div>
            <div class="hstack justify-content-between fw-semibold fs-5"><span>Total</span><span>{{ money($totals['total']) }}</span></div>
        </div>
    </div>
</div>
