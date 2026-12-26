<?php

use App\Enums\{Allergen, Unit};
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\{Ingredient, IngredientPack, MenuItemRecipe, Modifier, PurchaseItem, StockMovement, StockTransferItem};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Ingredients')] class extends Component
{
    use InteractsWithUi, WithTable;

    public ?int $editing = null;

    public bool $unitLocked = false;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'sku' => '', 'unit' => 'g', 'cost_per_unit' => '0', 'low_stock_threshold' => '0', 'allergens' => [], 'is_active' => true];

    /** @var list<array{id: ?int, name: string, units_per_pack: string}> */
    public array $packs = [];

    public function with(): array
    {
        return [
            'ingredients' => Ingredient::with(['packs', 'warehouseStock'])
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())->orWhere('sku', 'like', $this->searchTerm())))
                ->orderBy('name')->paginate(20),
            'units' => array_combine(array_column(Unit::cases(), 'value'), ['Grams (g)', 'Kilograms (kg)', 'Millilitres (ml)', 'Litres (L)', 'Pieces (pcs)']),
            'allergens' => collect(Allergen::cases())->mapWithKeys(fn ($a) => [$a->value => $a->label()]),
        ];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form', 'packs', 'unitLocked');
        if ($id) {
            $ingredient = Ingredient::with('packs')->findOrFail($id);
            $this->form = [
                'name' => $ingredient->name, 'sku' => $ingredient->sku ?? '', 'unit' => $ingredient->unit->value,
                'cost_per_unit' => qty($ingredient->cost_per_unit), 'low_stock_threshold' => qty($ingredient->low_stock_threshold),
                'allergens' => $ingredient->allergens ?? [], 'is_active' => $ingredient->is_active,
            ];
            $this->packs = $ingredient->packs->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'units_per_pack' => qty($p->units_per_pack)])->all();
            $this->unitLocked = $this->isUsed($id);
        }
        $this->openModal('ingredient');
    }

    public function addPack(): void
    {
        $this->packs[] = ['id' => null, 'name' => '', 'units_per_pack' => ''];
    }

    public function removePack(int $index): void
    {
        unset($this->packs[$index]);
        $this->packs = array_values($this->packs);
    }

    public function save(TenantContext $context): void
    {
        $unique = fn (string $column) => Rule::unique('ingredients', $column)->where('tenant_id', $context->tenantId())->ignore($this->editing);
        $this->validate([
            'form.name' => ['required', 'string', 'max:255', $unique('name')],
            'form.sku' => ['nullable', 'string', 'max:50', $unique('sku')],
            'form.unit' => ['required', Rule::enum(Unit::class)],
            'form.cost_per_unit' => 'required|numeric|decimal:0,6|min:0|max:99999',
            'form.low_stock_threshold' => 'required|numeric|decimal:0,4|min:0|max:99999999',
            'form.allergens' => 'array',
            'form.allergens.*' => Rule::enum(Allergen::class),
            'form.is_active' => 'boolean',
            'packs.*.name' => 'required|string|max:100|distinct:ignore_case',
            'packs.*.units_per_pack' => 'required|numeric|decimal:0,4|gt:0|max:99999999',
        ], [], ['form.name' => 'name', 'form.sku' => 'SKU', 'form.cost_per_unit' => 'cost', 'form.low_stock_threshold' => 'low-stock level',
            'packs.*.name' => 'pack name', 'packs.*.units_per_pack' => 'pack size']);

        DB::transaction(function () {
            $ingredient = $this->editing ? Ingredient::findOrFail($this->editing) : new Ingredient;
            $data = ['sku' => $this->form['sku'] ?: null] + $this->form;
            if ($ingredient->exists && $this->isUsed($ingredient->id)) {
                unset($data['unit']);
            }
            $ingredient->fill($data)->save();

            $ingredient->packs()->whereNotIn('id', array_filter(array_column($this->packs, 'id')))->delete();
            foreach ($this->packs as $pack) {
                $row = $pack['id'] ? $ingredient->packs()->findOrFail($pack['id']) : new IngredientPack(['ingredient_id' => $ingredient->id]);
                $row->fill(['name' => $pack['name'], 'units_per_pack' => $pack['units_per_pack']])->save();
            }
        });

        $this->closeModal('ingredient');
        $this->toast('Ingredient saved.');
    }

    /** Changing the unit after use would silently change every stored quantity. */
    private function isUsed(int $id): bool
    {
        foreach ([StockMovement::class, MenuItemRecipe::class, Modifier::class, PurchaseItem::class, StockTransferItem::class] as $model) {
            if ($model::where('ingredient_id', $id)->exists()) {
                return true;
            }
        }

        return false;
    }
}; ?>

<div>
    <x-ui.header title="Ingredients" parent="Stock">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New ingredient</button>
    </x-ui.header>

    <x-ui.table title="Ingredients" :rows="$ingredients" search="Search ingredients">
        <x-slot:head><th>Name</th><th>SKU</th><th>Average cost</th><th>In warehouse</th><th>Packs</th><th>Allergens</th><th>Status</th><th></th></x-slot:head>
        @foreach ($ingredients as $ingredient)
            <tr wire:key="{{ $ingredient->id }}">
                <td class="fw-medium">{{ $ingredient->name }}</td>
                <td>{{ $ingredient->sku ?? '-' }}</td>
                <td>£{{ qty($ingredient->cost_per_unit) }} / {{ $ingredient->unit->value }}</td>
                <td>{{ qty($ingredient->warehouseStock?->quantity) }} {{ $ingredient->unit->value }}</td>
                <td class="text-wrap">{{ $ingredient->packs->pluck('name')->join(', ') ?: '-' }}</td>
                <td class="text-wrap">
                    @foreach ($ingredient->allergens ?? [] as $allergen)
                        <x-ui.badge color="warning">{{ $allergens[$allergen] ?? $allergen }}</x-ui.badge>
                    @endforeach
                </td>
                <td><x-ui.status :active="$ingredient->is_active" /></td>
                <td class="text-end"><x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $ingredient->id }})" /></td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="ingredient" size="lg" :title="$editing ? 'Edit ingredient' : 'New ingredient'" submit="save">
        <div class="row">
            <x-ui.input col="col-md-6 mb-4" label="Name" model="form.name" required />
            <x-ui.input col="col-md-6 mb-4" label="SKU" model="form.sku" />
            <x-ui.select col="col-md-4 mb-4" label="Unit" model="form.unit" :options="$units" live :disabled="$unitLocked"
                :hint="$unitLocked ? 'Locked, because this ingredient is already in use.' : 'Use grams or millilitres for recipe ingredients.'" />
            <x-ui.input col="col-md-4 mb-4" :label="'Cost per '.$form['unit']" model="form.cost_per_unit" prefix="£" inputmode="decimal" hint="Ex VAT. Purchases update it." required />
            <x-ui.input col="col-md-4 mb-4" label="Low-stock level" model="form.low_stock_threshold" :suffix="$form['unit']" inputmode="decimal" required />
            <x-ui.choices col="col-12 mb-4" label="Allergens" model="form.allergens" :options="$allergens" multiple hint="Shown on every menu item that uses this ingredient." />
        </div>
        <div class="hstack justify-content-between mb-3">
            <h6 class="mb-0">Pack sizes</h6>
            <button type="button" class="btn btn-sm btn-light-primary" wire:click="addPack"><i class="ri-add-line me-1"></i>Add pack</button>
        </div>
        @forelse ($packs as $i => $pack)
            <div class="row g-2 align-items-start" wire:key="pack-{{ $i }}">
                <x-ui.input col="col-6 mb-3" model="packs.{{ $i }}.name" placeholder="Box 6 kg" aria-label="Pack name" />
                <x-ui.input col="col-5 mb-3" model="packs.{{ $i }}.units_per_pack" :suffix="$form['unit']" placeholder="6000" inputmode="decimal" aria-label="Pack size" />
                <div class="col-1"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removePack({{ $i }})" /></div>
            </div>
        @empty
            <p class="text-muted">No packs. Purchases will be entered in {{ $form['unit'] }}.</p>
        @endforelse
        <x-ui.switch label="Active" model="form.is_active" />
    </x-ui.modal>
</div>
