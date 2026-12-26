@props(['movements'])
@php($labels = ['purchase' => ['Purchase', 'success'], 'transfer_out' => ['Sent to shop', 'info'], 'transfer_in' => ['Received', 'success'], 'transfer_return' => ['Returned', 'warning'], 'sale_deduction' => ['Sale', 'primary'], 'sale_return' => ['Sale returned', 'warning'], 'wastage' => ['Wastage', 'danger'], 'adjustment' => ['Stock count', 'secondary']])
<x-ui.table title="Stock history" :rows="$movements" empty="No stock movements yet.">
    <x-slot:head><th>When</th><th>Ingredient</th><th>Type</th><th class="text-end">Change</th><th class="text-end">Balance</th><th>Notes</th><th>By</th></x-slot:head>
    @foreach ($movements as $movement)
        <tr wire:key="m{{ $movement->id }}">
            <td>{{ local_time($movement->created_at) }}</td>
            <td class="fw-medium">{{ $movement->ingredient->name }}</td>
            <td><x-ui.badge :color="$labels[$movement->type->value][1]">{{ $labels[$movement->type->value][0] }}</x-ui.badge></td>
            <td class="text-end {{ str_starts_with($movement->quantity_change, '-') ? 'text-danger' : 'text-success' }}">{{ str_starts_with($movement->quantity_change, '-') ? '' : '+' }}{{ qty($movement->quantity_change) }} {{ $movement->ingredient->unit->value }}</td>
            <td class="text-end">{{ qty($movement->balance_after) }}</td>
            <td class="text-wrap">{{ $movement->notes ?? '-' }}</td>
            <td>{{ $movement->creator?->name ?? '-' }}</td>
        </tr>
    @endforeach
</x-ui.table>
