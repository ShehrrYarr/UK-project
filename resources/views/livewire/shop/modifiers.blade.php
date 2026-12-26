<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Ingredient, Modifier, ModifierGroup};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Modifiers')] class extends Component
{
    use InteractsWithUi;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'min_select' => '0', 'max_select' => '', 'sort_order' => '0', 'is_active' => true];

    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function with(): array
    {
        return [
            'groups' => ModifierGroup::with(['modifiers.ingredient'])->orderBy('sort_order')->orderBy('id')->get(),
            'ingredients' => Ingredient::where('is_active', true)->orWhereIn('id', array_filter(array_column($this->rows, 'ingredient_id')))->orderBy('name')->get()->keyBy('id'),
        ];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form', 'rows');
        if ($id) {
            $group = ModifierGroup::with('modifiers')->findOrFail($id);
            $this->form = ['name' => $group->name, 'min_select' => (string) $group->min_select, 'max_select' => (string) $group->max_select,
                'sort_order' => (string) $group->sort_order, 'is_active' => $group->is_active];
            $this->rows = $group->modifiers->sortBy('sort_order')->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'price' => $m->price, 'action' => $m->action,
                'ingredient_id' => (string) $m->ingredient_id, 'ingredient_qty' => $m->ingredient_qty === null ? '' : qty($m->ingredient_qty), 'is_active' => $m->is_active])->values()->all();
        } else {
            $this->addRow();
        }
        $this->openModal('group');
    }

    public function addRow(): void
    {
        $this->rows[] = ['id' => null, 'name' => '', 'price' => '0', 'action' => 'add', 'ingredient_id' => '', 'ingredient_qty' => '', 'is_active' => true];
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
    }

    public function save(TenantContext $context): void
    {
        $this->validate([
            'form.name' => 'required|string|max:100',
            'form.min_select' => 'required|integer|min:0|max:20',
            'form.max_select' => ['nullable', 'integer', 'min:1', 'max:20', 'gte:form.min_select'],
            'form.sort_order' => 'required|integer|min:0|max:9999',
            'form.is_active' => 'boolean',
            'rows' => 'required|array|min:'.max(1, (int) $this->form['min_select']),
            'rows.*.name' => 'required|string|max:100',
            'rows.*.price' => 'required|numeric|decimal:0,2|min:0|max:9999',
            'rows.*.action' => 'required|in:add,remove',
            'rows.*.ingredient_id' => ['nullable', 'required_if:rows.*.action,remove', Rule::exists('ingredients', 'id')->where('tenant_id', $context->tenantId())],
            'rows.*.ingredient_qty' => 'nullable|numeric|decimal:0,4|gt:0|max:9999999',
        ], [
            'form.max_select.gte' => 'The maximum cannot be lower than the minimum.', 'rows.required' => 'Add at least one option.',
            'rows.min' => 'Add enough options to meet the minimum.', 'rows.*.ingredient_id.required_if' => 'Choose what to leave out.',
        ], ['form.name' => 'name', 'form.min_select' => 'minimum', 'form.max_select' => 'maximum', 'rows.*.name' => 'name', 'rows.*.price' => 'price',
            'rows.*.ingredient_qty' => 'quantity', 'rows.*.ingredient_id' => 'ingredient']);

        foreach ($this->rows as $i => $row) {
            if ($row['action'] === 'add' && $row['ingredient_id'] !== '' && $row['ingredient_qty'] === '') {
                $this->addError("rows.{$i}.ingredient_qty", 'Enter how much is used.');

                return;
            }
        }

        DB::transaction(function () {
            $group = $this->editing ? ModifierGroup::findOrFail($this->editing) : new ModifierGroup;
            $group->fill(['max_select' => $this->form['max_select'] === '' ? null : $this->form['max_select']] + $this->form)->save();
            // Orders keep their own copy of each modifier, so removing one never changes a past receipt.
            $group->modifiers()->whereNotIn('id', array_filter(array_column($this->rows, 'id')))->delete();
            foreach ($this->rows as $i => $row) {
                $modifier = $row['id'] ? $group->modifiers()->findOrFail($row['id']) : new Modifier(['modifier_group_id' => $group->id]);
                $modifier->fill(['name' => $row['name'], 'price' => $row['price'], 'action' => $row['action'], 'ingredient_id' => $row['ingredient_id'] ?: null,
                    'ingredient_qty' => $row['action'] === 'add' && $row['ingredient_id'] ? $row['ingredient_qty'] : null, 'is_active' => $row['is_active'], 'sort_order' => $i])->save();
            }
        });
        $this->closeModal('group');
        $this->toast('Modifier group saved.');
    }

    public function delete(int $id): void
    {
        ModifierGroup::findOrFail($id)->delete();
        $this->toast('Modifier group deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Modifiers" parent="Menu">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New group</button>
    </x-ui.header>

    <x-ui.table title="Modifier groups" :rows="$groups" empty="No modifier groups yet.">
        <x-slot:head><th>Group</th><th>Rule</th><th>Options</th><th>Status</th><th></th></x-slot:head>
        @foreach ($groups as $group)
            <tr wire:key="{{ $group->id }}">
                <td class="fw-medium">{{ $group->name }}</td>
                <td>{{ $group->min_select ? 'Required, ' : 'Optional, ' }}{{ $group->min_select ? 'at least '.$group->min_select.', ' : '' }}{{ $group->max_select ? 'up to '.$group->max_select : 'no maximum' }}</td>
                <td class="text-wrap">
                    @foreach ($group->modifiers->sortBy('sort_order') as $modifier)
                        <x-ui.badge :color="$modifier->action === 'remove' ? 'danger' : 'primary'">{{ $modifier->name }}{{ bccomp($modifier->price, '0', 2) > 0 ? ' +'.money($modifier->price) : '' }}</x-ui.badge>
                    @endforeach
                </td>
                <td><x-ui.status :active="$group->is_active" /></td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $group->id }})" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this group? It is removed from every menu item.', () => $wire.delete({{ $group->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="group" size="xl" :title="$editing ? 'Edit modifier group' : 'New modifier group'" submit="save">
        <div class="row">
            <x-ui.input col="col-md-5 mb-4" label="Name" model="form.name" placeholder="Choose a sauce" required />
            <x-ui.input col="col-4 col-md-2 mb-4" label="Minimum" model="form.min_select" inputmode="numeric" hint="0 = optional" />
            <x-ui.input col="col-4 col-md-3 mb-4" label="Maximum" model="form.max_select" inputmode="numeric" hint="Empty = no limit" />
            <x-ui.input col="col-4 col-md-2 mb-4" label="Order" model="form.sort_order" inputmode="numeric" />
        </div>
        <div class="hstack justify-content-between mb-3"><h6 class="mb-0">Options</h6><button type="button" class="btn btn-sm btn-light-primary" wire:click="addRow"><i class="ri-add-line me-1"></i>Add option</button></div>
        @error('rows') <div class="alert alert-danger">{{ $message }}</div> @enderror
        @foreach ($rows as $i => $row)
            <div class="row g-2 align-items-start" wire:key="row{{ $i }}">
                <x-ui.input col="col-md-3 mb-3" model="rows.{{ $i }}.name" placeholder="Name" aria-label="Name" />
                <x-ui.input col="col-6 col-md-2 mb-3" model="rows.{{ $i }}.price" prefix="+£" inputmode="decimal" aria-label="Price" />
                <x-ui.select col="col-6 col-md-2 mb-3" model="rows.{{ $i }}.action" :options="['add' => 'Adds', 'remove' => 'Leaves out']" live aria-label="Effect on the recipe" />
                <x-ui.select col="col-6 col-md-2 mb-3" model="rows.{{ $i }}.ingredient_id" :options="$ingredients->pluck('name', 'id')" placeholder="No ingredient" live aria-label="Ingredient" />
                @if ($row['action'] === 'add')
                    <x-ui.input col="col-4 col-md-2 mb-3" model="rows.{{ $i }}.ingredient_qty" :suffix="$ingredients->get((int) $row['ingredient_id'])?->unit->value ?? '-'" inputmode="decimal" aria-label="Quantity" />
                @else
                    <div class="col-4 col-md-2 mb-3"></div>
                @endif
                <div class="col-2 col-md-1 text-end"><x-ui.action icon="ri-delete-bin-line" color="danger" label="Remove" wire:click="removeRow({{ $i }})" /></div>
            </div>
        @endforeach
        <x-ui.switch label="Active" model="form.is_active" />
    </x-ui.modal>
</div>
