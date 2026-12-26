<?php

use App\Enums\Unit;
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Ingredient, ShopStock, StockMovement};
use App\Services\InventoryService;
use App\Support\UnitConverter;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Shop stock')] class extends Component
{
    use InteractsWithUi, WithTable;

    #[Url(except: 'stock')]
    public string $tab = 'stock';

    #[Url(except: false)]
    public bool $lowOnly = false;

    /** @var array<string, string> */
    public array $waste = ['ingredient_id' => '', 'quantity' => '', 'unit' => '', 'reason' => '', 'details' => ''];

    public ?int $counting = null;

    /** @var array<string, string> */
    public array $count = ['quantity' => '', 'reason' => '', 'threshold' => ''];

    public function updatedLowOnly(): void
    {
        $this->resetPage();
    }

    public function updatedWasteIngredientId(string $id): void
    {
        $this->waste['unit'] = Ingredient::find((int) $id)?->unit->value ?? '';
    }

    public function show(string $tab): void
    {
        $this->tab = $tab;
        $this->resetPage();
    }

    public function with(): array
    {
        $term = $this->searchTerm();
        $chosen = Ingredient::find((int) $this->waste['ingredient_id']);

        return [
            'stocks' => $this->tab === 'stock' ? ShopStock::with('ingredient')->join('ingredients', 'ingredients.id', '=', 'shop_stocks.ingredient_id')->select('shop_stocks.*')
                ->when($this->search !== '', fn ($q) => $q->where('ingredients.name', 'like', $term))
                ->when($this->lowOnly, fn ($q) => $q->whereRaw('shop_stocks.quantity <= coalesce(shop_stocks.low_stock_threshold, ingredients.low_stock_threshold)'))
                ->orderBy('ingredients.name')->paginate(20) : null,
            'movements' => $this->tab === 'history' ? StockMovement::with(['ingredient', 'creator'])->where('shop_id', app(TenantContext::class)->shopId())
                ->when($this->search !== '', fn ($q) => $q->whereHas('ingredient', fn ($q) => $q->where('name', 'like', $term)))
                ->latest('id')->paginate(25) : null,
            'ingredients' => Ingredient::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'wasteUnits' => $chosen ? collect(Unit::cases())->filter(fn ($u) => UnitConverter::compatible($u, $chosen->unit))->mapWithKeys(fn ($u) => [$u->value => $u->value]) : [],
            'countIngredient' => $this->counting ? Ingredient::find($this->counting) : null,
            'reasons' => ['Expired', 'Spoiled', 'Dropped or damaged', 'Overcooked', 'Staff meal', 'Other'],
        ];
    }

    public function logWaste(TenantContext $context, InventoryService $inventory): void
    {
        $this->validate([
            'waste.ingredient_id' => ['required', Rule::exists('ingredients', 'id')->where('tenant_id', $context->tenantId())],
            'waste.quantity' => 'required|numeric|decimal:0,4|gt:0|max:9999999',
            'waste.unit' => ['required', Rule::enum(Unit::class)],
            'waste.reason' => 'required|string|max:50',
            'waste.details' => 'nullable|string|max:150',
        ], [], ['waste.ingredient_id' => 'ingredient', 'waste.quantity' => 'quantity', 'waste.unit' => 'unit', 'waste.reason' => 'reason']);

        $ingredient = Ingredient::findOrFail((int) $this->waste['ingredient_id']);
        try {
            $quantity = UnitConverter::convert($this->waste['quantity'], Unit::from($this->waste['unit']), $ingredient->unit);
        } catch (InvalidArgumentException $e) {
            $this->addError('waste.quantity', $e->getMessage());

            return;
        }
        $reason = $this->waste['reason'].($this->waste['details'] !== '' ? ': '.$this->waste['details'] : '');
        $inventory->recordWastage($context->shop(), $ingredient, $quantity, $reason, Auth::guard('web')->user());
        $this->reset('waste');
        $this->closeModal('waste');
        $this->toast('Wastage recorded.');
    }

    public function editCount(int $stockId): void
    {
        $stock = ShopStock::findOrFail($stockId);
        $this->counting = $stock->ingredient_id;
        $this->count = ['quantity' => qty($stock->quantity), 'reason' => '', 'threshold' => $stock->low_stock_threshold === null ? '' : qty($stock->low_stock_threshold)];
        $this->openModal('count');
    }

    public function saveCount(TenantContext $context, InventoryService $inventory): void
    {
        $stock = ShopStock::where('ingredient_id', $this->counting)->firstOrFail();
        $changes = is_numeric($this->count['quantity']) && bccomp($this->count['quantity'], $stock->quantity, 4) !== 0;
        $this->validate([
            // A shop can be below zero after offline sales, so an unchanged figure is allowed.
            'count.quantity' => ['required', 'numeric', 'decimal:0,4', $changes ? 'min:0' : 'max:99999999', 'max:99999999'],
            'count.reason' => [Rule::requiredIf($changes), 'nullable', 'string', 'max:255'],
            'count.threshold' => 'nullable|numeric|decimal:0,4|min:0|max:99999999',
        ], [], ['count.quantity' => 'counted quantity', 'count.reason' => 'reason', 'count.threshold' => 'low-stock level']);

        $stock->update(['low_stock_threshold' => $this->count['threshold'] === '' ? null : $this->count['threshold']]);
        if ($changes) {
            $inventory->adjustTo($context->shop(), Ingredient::findOrFail($this->counting), $this->count['quantity'], $this->count['reason'], Auth::guard('web')->user());
        }
        $this->closeModal('count');
        $this->toast('Stock saved.');
    }
}; ?>

<div>
    <x-ui.header title="Shop stock" parent="Stock">
        <button type="button" class="btn btn-light-danger" data-bs-toggle="modal" data-bs-target="#waste"><i class="ri-delete-bin-line me-1"></i>Log wastage</button>
        <a href="{{ route('shop.transfers') }}" wire:navigate class="btn btn-primary">Request stock</a>
    </x-ui.header>

    <ul class="nav nav-pills mb-4 gap-2">
        @foreach (['stock' => 'Stock', 'history' => 'History'] as $key => $label)
            <li class="nav-item"><button type="button" class="nav-link {{ $tab === $key ? 'active' : '' }}" wire:click="show('{{ $key }}')">{{ $label }}</button></li>
        @endforeach
    </ul>

    @if ($stocks)
        <x-ui.table title="Stock" :rows="$stocks" search="Search ingredients" empty="No stock yet. It appears here once a delivery is received.">
            <x-slot:filters>
                <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="low-only" wire:model.live="lowOnly"><label class="form-check-label" for="low-only">Low only</label></div>
            </x-slot:filters>
            <x-slot:head><th>Ingredient</th><th class="text-end">In stock</th><th class="text-end">Low-stock level</th><th></th><th></th></x-slot:head>
            @foreach ($stocks as $stock)
                <tr wire:key="s{{ $stock->id }}">
                    <td class="fw-medium">{{ $stock->ingredient->name }}</td>
                    <td class="text-end {{ str_starts_with($stock->quantity, '-') ? 'text-danger' : '' }}">{{ qty($stock->quantity) }} {{ $stock->ingredient->unit->value }}</td>
                    <td class="text-end">{{ qty($stock->low_stock_threshold ?? $stock->ingredient->low_stock_threshold) }}</td>
                    <td>@if ($stock->isLow()) <x-ui.badge color="danger">Low</x-ui.badge> @endif</td>
                    <td class="text-end"><x-ui.action icon="ri-scales-3-line" label="Count or set level" wire:click="editCount({{ $stock->id }})" /></td>
                </tr>
            @endforeach
        </x-ui.table>
    @else
        <x-stock.movements :movements="$movements" />
    @endif

    <x-ui.modal id="waste" title="Log wastage" submit="logWaste" button="Record wastage">
        <x-ui.select label="Ingredient" model="waste.ingredient_id" :options="$ingredients" placeholder="Choose..." live required />
        <div class="row">
            <x-ui.input col="col-8 mb-4" label="Quantity" model="waste.quantity" inputmode="decimal" required />
            <x-ui.select col="col-4 mb-4" label="Unit" model="waste.unit" :options="$wasteUnits" />
        </div>
        <x-ui.select label="Reason" model="waste.reason" :options="array_combine($reasons, $reasons)" placeholder="Choose..." required />
        <x-ui.input label="Details" model="waste.details" />
    </x-ui.modal>

    <x-ui.modal id="count" :title="$countIngredient->name ?? 'Stock'" submit="saveCount">
        <x-ui.input label="Counted quantity" model="count.quantity" :suffix="$countIngredient?->unit->value ?? ''" inputmode="decimal" required />
        <x-ui.input label="Reason" model="count.reason" placeholder="Weekly stock count" hint="Needed when the quantity changes." />
        <x-ui.input label="Low-stock level for this shop" model="count.threshold" :suffix="$countIngredient?->unit->value ?? ''" inputmode="decimal" :hint="'Leave empty to use the brand level: '.qty($countIngredient?->low_stock_threshold)" />
    </x-ui.modal>
</div>
