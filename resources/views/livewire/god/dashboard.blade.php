<?php

use App\Models\{Order, Shop, Tenant, User};
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Dashboard')] class extends Component
{
    public function with(): array
    {
        return [
            'tenants' => Tenant::count(),
            'suspended' => Tenant::where('is_active', false)->count(),
            'shops' => Shop::where('is_active', true)->count(),
            'users' => User::whereNotNull('tenant_id')->where('is_active', true)->count(),
            'orders' => Order::where('placed_at', '>=', now('Europe/London')->startOfDay()->utc())->count(),
            'recent' => Tenant::with('plan')->withCount('shops')->latest('id')->limit(5)->get(),
            'health' => $this->health(),
        ];
    }

    /** @return list<array{string, bool, string}> */
    private function health(): array
    {
        $start = microtime(true);
        $version = DB::scalar('select version()');
        $ms = round((microtime(true) - $start) * 1000);
        $failed = DB::table('failed_jobs')->count();
        $freeGb = round((disk_free_space(storage_path()) ?: 0) / 1024 ** 3, 1);

        return [
            ['Database', true, "MySQL {$version}, {$ms} ms"],
            ['Storage', is_writable(storage_path('app')), is_writable(storage_path('app')) ? 'Writable' : 'Not writable'],
            ['Free disk space', $freeGb > 1, "{$freeGb} GB"],
            ['Failed background jobs', $failed === 0, (string) $failed],
            ['Debug mode', ! config('app.debug') || app()->isLocal(), config('app.debug') ? 'On' : 'Off'],
        ];
    }
}; ?>

<div>
    <x-ui.header title="Dashboard" parent="Platform" />

    <div class="row">
        <x-ui.stat icon="ri-building-line" label="Tenants" :value="$tenants" :hint="$suspended.' suspended'" />
        <x-ui.stat icon="ri-store-2-line" color="success" label="Active shops" :value="$shops" />
        <x-ui.stat icon="ri-team-line" color="info" label="Active users" :value="$users" />
        <x-ui.stat icon="ri-file-list-3-line" color="warning" label="Orders today" :value="$orders" />
    </div>

    <div class="row">
        <div class="col-xl-7">
            <x-ui.table title="Newest tenants" :rows="$recent" empty="No tenants yet.">
                <x-slot:head><th>Name</th><th>Login</th><th>Shops</th><th>Plan</th><th>Status</th></x-slot:head>
                @foreach ($recent as $tenant)
                    <tr wire:key="{{ $tenant->id }}">
                        <td class="fw-medium">{{ $tenant->name }}</td>
                        <td><a href="{{ url($tenant->slug.'/login') }}" target="_blank">/{{ $tenant->slug }}/login</a></td>
                        <td>{{ $tenant->shops_count }}</td>
                        <td>{{ $tenant->plan?->name ?? 'Unlimited' }}</td>
                        <td><x-ui.status :active="$tenant->is_active" /></td>
                    </tr>
                @endforeach
            </x-ui.table>
        </div>
        <div class="col-xl-5">
            <x-ui.table title="System health">
                <x-slot:head><th>Check</th><th>Detail</th><th></th></x-slot:head>
                @foreach ($health as [$name, $ok, $detail])
                    <tr>
                        <td>{{ $name }}</td>
                        <td>{{ $detail }}</td>
                        <td><x-ui.badge :color="$ok ? 'success' : 'danger'">{{ $ok ? 'OK' : 'Check' }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
        </div>
    </div>
</div>
