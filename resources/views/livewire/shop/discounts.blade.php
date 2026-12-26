<?php

use App\Enums\AmountType;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{Discount, Order};
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Discounts')] class extends Component
{
    use InteractsWithUi;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'type' => 'percent', 'value' => '', 'is_active' => true];

    public function with(): array
    {
        return ['discounts' => Discount::orderBy('name')->get()];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $discount = Discount::findOrFail($id);
            $this->form = ['name' => $discount->name, 'type' => $discount->type->value, 'value' => qty($discount->value), 'is_active' => $discount->is_active];
        }
        $this->openModal('discount');
    }

    public function save(): void
    {
        $this->validate([
            'form.name' => 'required|string|max:100',
            'form.type' => ['required', Rule::enum(AmountType::class)],
            'form.value' => ['required', 'numeric', 'decimal:0,2', 'gt:0', $this->form['type'] === 'percent' ? 'max:100' : 'max:9999'],
            'form.is_active' => 'boolean',
        ], [], ['form.name' => 'name', 'form.value' => 'amount']);
        ($this->editing ? Discount::findOrFail($this->editing) : new Discount)->fill($this->form)->save();
        $this->closeModal('discount');
        $this->toast('Discount saved.');
    }

    public function delete(int $id): void
    {
        $discount = Discount::findOrFail($id);
        if (Order::where('discount_id', $id)->exists()) {
            $this->toast('This discount is used on past orders. Deactivate it instead.', 'error');

            return;
        }
        $discount->delete();
        $this->toast('Discount deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Discounts" parent="Menu">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New discount</button>
    </x-ui.header>
    <x-ui.table title="Discounts cashiers can use" :rows="$discounts" empty="No discounts, so cashiers cannot give any.">
        <x-slot:head><th>Name</th><th>Amount</th><th>Status</th><th></th></x-slot:head>
        @foreach ($discounts as $discount)
            <tr wire:key="{{ $discount->id }}">
                <td class="fw-medium">{{ $discount->name }}</td>
                <td>{{ $discount->type === \App\Enums\AmountType::Percent ? qty($discount->value).'%' : money($discount->value) }}</td>
                <td><x-ui.status :active="$discount->is_active" /></td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $discount->id }})" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this discount?', () => $wire.delete({{ $discount->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <x-ui.modal id="discount" :title="$editing ? 'Edit discount' : 'New discount'" submit="save">
        <x-ui.input label="Name" model="form.name" placeholder="Student 10%" required />
        <div class="row">
            <x-ui.select col="col-sm-6 mb-4" label="Type" model="form.type" :options="['percent' => 'Percentage', 'fixed' => 'Fixed amount']" live />
            <x-ui.input col="col-sm-6 mb-4" label="Amount" model="form.value" inputmode="decimal" :suffix="$form['type'] === 'percent' ? '%' : null" :prefix="$form['type'] === 'percent' ? null : '£'" required />
        </div>
        <x-ui.switch label="Active" model="form.is_active" />
    </x-ui.modal>
</div>
