<?php

use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\Supplier;
use App\Tenancy\TenantContext;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Suppliers')] class extends Component
{
    use InteractsWithUi, WithTable;

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['name' => '', 'contact_name' => '', 'email' => '', 'phone' => '', 'address' => '', 'is_active' => true];

    public function with(): array
    {
        return ['suppliers' => Supplier::withCount('purchases')
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $this->searchTerm())->orWhere('contact_name', 'like', $this->searchTerm())))
            ->orderBy('name')->paginate(15)];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        if ($id) {
            $supplier = Supplier::findOrFail($id);
            foreach (array_keys($this->form) as $key) {
                $this->form[$key] = $supplier->{$key} ?? '';
            }
        }
        $this->openModal('supplier');
    }

    public function save(TenantContext $context): void
    {
        $this->validate([
            'form.name' => ['required', 'string', 'max:255', Rule::unique('suppliers', 'name')->where('tenant_id', $context->tenantId())->ignore($this->editing)],
            'form.contact_name' => 'nullable|string|max:255',
            'form.email' => 'nullable|email|max:255',
            'form.phone' => 'nullable|string|max:30',
            'form.address' => 'nullable|string|max:1000',
            'form.is_active' => 'boolean',
        ], [], ['form.name' => 'name', 'form.email' => 'email']);

        $supplier = $this->editing ? Supplier::findOrFail($this->editing) : new Supplier;
        $supplier->fill(array_map(fn ($value) => $value === '' ? null : $value, $this->form))->save();
        $this->closeModal('supplier');
        $this->toast('Supplier saved.');
    }

    public function delete(int $id): void
    {
        $supplier = Supplier::withCount('purchases')->findOrFail($id);
        if ($supplier->purchases_count > 0) {
            $this->toast('This supplier has purchases. Deactivate it instead.', 'error');

            return;
        }
        $supplier->delete();
        $this->toast('Supplier deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Suppliers" parent="Stock">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New supplier</button>
    </x-ui.header>

    <x-ui.table title="Suppliers" :rows="$suppliers" search="Search suppliers">
        <x-slot:head><th>Name</th><th>Contact</th><th>Email</th><th>Phone</th><th>Purchases</th><th>Status</th><th></th></x-slot:head>
        @foreach ($suppliers as $supplier)
            <tr wire:key="{{ $supplier->id }}">
                <td class="fw-medium">{{ $supplier->name }}</td>
                <td>{{ $supplier->contact_name ?? '-' }}</td>
                <td>{{ $supplier->email ?? '-' }}</td>
                <td>{{ $supplier->phone ?? '-' }}</td>
                <td>{{ $supplier->purchases_count }}</td>
                <td><x-ui.status :active="$supplier->is_active" /></td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $supplier->id }})" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this supplier?', () => $wire.delete({{ $supplier->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="supplier" :title="$editing ? 'Edit supplier' : 'New supplier'" submit="save">
        <x-ui.input label="Name" model="form.name" required />
        <x-ui.input label="Contact name" model="form.contact_name" />
        <div class="row">
            <x-ui.input col="col-sm-6 mb-4" label="Email" model="form.email" type="email" />
            <x-ui.input col="col-sm-6 mb-4" label="Phone" model="form.phone" />
        </div>
        <x-ui.textarea label="Address" model="form.address" />
        <x-ui.switch label="Active" model="form.is_active" />
    </x-ui.modal>
</div>
