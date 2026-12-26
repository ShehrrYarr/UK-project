<?php

use App\Models\{Order, User};
use App\Tenancy\TenantContext;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Shop staff')] class extends Component
{
    public function with(TenantContext $context): array
    {
        $today = now(tenant_timezone())->toDateString();

        return [
            'users' => User::whereHas('shops', fn ($q) => $q->whereKey($context->shopId()))->orderBy('role')->orderBy('name')->get(),
            'sales' => Order::countsAsSale()->where('business_date', $today)->groupBy('created_by')
                ->selectRaw('created_by, count(*) as orders, sum(total_amount) as total')->toBase()->get()->keyBy('created_by'),
        ];
    }
}; ?>

<div>
    <x-ui.header title="Staff" parent="Set up" />
    <x-ui.table title="People at this shop" :rows="$users" empty="No staff are assigned to this shop yet.">
        <x-slot:head><th>Name</th><th>Email</th><th>Role</th><th>Till PIN</th><th class="text-end">Orders today</th><th class="text-end">Sales today</th><th>Status</th></x-slot:head>
        @foreach ($users as $user)
            <tr wire:key="{{ $user->id }}">
                <td class="fw-medium">{{ $user->name }}</td>
                <td>{{ $user->email }}</td>
                <td><x-ui.badge color="info">{{ $user->role->label() }}</x-ui.badge></td>
                <td>{{ $user->pin_code ? 'Set' : '-' }}</td>
                <td class="text-end">{{ $sales[$user->id]->orders ?? 0 }}</td>
                <td class="text-end">{{ money($sales[$user->id]->total ?? '0') }}</td>
                <td><x-ui.status :active="$user->is_active" /></td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="text-muted fs-12">Accounts, PINs and shop assignments are managed by head office.</p>
</div>
