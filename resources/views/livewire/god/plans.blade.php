<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Plan;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Plans')] class extends Component
{
    use InteractsWithUi;

    public ?int $editing = null;

    public string $name = '';

    public string $max_shops = '';

    public string $max_users = '';

    public bool $online_ordering = true;

    public bool $is_active = true;

    public function with(): array
    {
        return ['plans' => Plan::withCount('tenants')->orderBy('name')->get()];
    }

    public function edit(?int $id = null): void
    {
        $plan = $id ? Plan::findOrFail($id) : new Plan(['is_active' => true, 'online_ordering' => true]);
        $this->editing = $id;
        $this->name = $plan->name ?? '';
        $this->max_shops = (string) ($plan->max_shops ?? '');
        $this->max_users = (string) ($plan->max_users ?? '');
        $this->online_ordering = $plan->online_ordering;
        $this->is_active = $plan->is_active;
        $this->openModal('plan');
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => 'required|string|max:100|unique:plans,name,'.($this->editing ?? 'NULL'),
            'max_shops' => 'nullable|integer|min:1|max:100000',
            'max_users' => 'nullable|integer|min:1|max:100000',
            'online_ordering' => 'boolean',
            'is_active' => 'boolean',
        ]);
        $data['max_shops'] = $data['max_shops'] ?: null;
        $data['max_users'] = $data['max_users'] ?: null;
        Plan::updateOrCreate(['id' => $this->editing], $data);
        $this->closeModal('plan');
        $this->toast('Plan saved.');
    }

    public function delete(int $id): void
    {
        $plan = Plan::withCount('tenants')->findOrFail($id);
        if ($plan->tenants_count > 0) {
            $this->toast('Move its tenants to another plan first.', 'error');

            return;
        }
        $plan->delete();
        $this->toast('Plan deleted.');
    }
}; ?>

<div>
    <x-ui.header title="Plans" parent="Platform">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New plan</button>
    </x-ui.header>

    <x-ui.table title="Plans" :rows="$plans" empty="No plans yet. Tenants without a plan are unlimited.">
        <x-slot:head><th>Name</th><th>Shops allowed</th><th>Users allowed</th><th>Online ordering</th><th>Tenants</th><th>Status</th><th></th></x-slot:head>
        @foreach ($plans as $plan)
            <tr wire:key="{{ $plan->id }}">
                <td class="fw-medium">{{ $plan->name }}</td>
                <td>{{ $plan->max_shops ?? 'Unlimited' }}</td>
                <td>{{ $plan->max_users ?? 'Unlimited' }}</td>
                <td>{{ $plan->online_ordering ? 'Included' : 'Not included' }}</td>
                <td>{{ $plan->tenants_count }}</td>
                <td><x-ui.status :active="$plan->is_active" /></td>
                <td class="text-end">
                    <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $plan->id }})" />
                    <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Delete this plan?', () => $wire.delete({{ $plan->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal id="plan" :title="$editing ? 'Edit plan' : 'New plan'" submit="save">
        <x-ui.input label="Name" model="name" required />
        <div class="row">
            <x-ui.input col="col-sm-6 mb-4" label="Shops allowed" model="max_shops" type="number" min="1" hint="Leave empty for unlimited." />
            <x-ui.input col="col-sm-6 mb-4" label="Users allowed" model="max_users" type="number" min="1" hint="Leave empty for unlimited." />
        </div>
        <x-ui.switch label="Include online ordering" model="online_ordering" hint="Without it, the brand's address shows only its staff login." />
        <x-ui.switch label="Active" model="is_active" />
    </x-ui.modal>
</div>
