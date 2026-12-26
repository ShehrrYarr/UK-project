@props(['online', 'late' => false, 'earlier' => false, 'drivers' => [], 'courier' => null])
@php($tracked = new \App\Support\TrackedOrder($online))
@php($order = $online->order)
<tr {{ $attributes }}>
    <td class="fw-medium">{{ $order?->order_no ?? '-' }}<div><x-ui.badge :color="$online->isDelivery() ? 'primary' : 'info'">{{ $online->isDelivery() ? 'Delivery' : 'Collection' }}</x-ui.badge></div></td>
    <td class="{{ $late ? 'text-danger fw-semibold' : '' }}">{{ local_time($earlier ? $online->placed_at : $online->due_at, 'H:i') }}{{ $late ? ' late' : '' }}</td>
    <td class="text-wrap">{{ $online->customer_name }}<div class="text-muted fs-12">{{ $online->customer_phone }}</div>@if ($online->isDelivery()) <div class="text-muted fs-12">{{ $online->address() }}</div> @endif</td>
    <td class="text-wrap">
        @if ($order) <x-ui.badge :color="['cancelled' => 'danger', 'ready' => 'success', 'out' => 'primary', 'done' => 'secondary'][$tracked->stage()] ?? 'info'">{{ ['accepted' => 'New', 'preparing' => 'Preparing', 'ready' => 'Ready', 'out' => 'On its way', 'done' => $online->isDelivery() ? 'Delivered' : 'Collected', 'cancelled' => 'Cancelled'][$tracked->stage()] }}</x-ui.badge>
        @else <x-ui.badge color="danger">{{ $online->state === \App\Enums\OnlineOrderState::Rejected ? 'Rejected' : 'Not answered' }}</x-ui.badge><div class="text-muted fs-12">{{ $online->close_reason }}</div> @endif
    </td>
    <td class="text-wrap">
        @if (! $online->isDelivery()) <span class="text-muted">-</span>
        @elseif ($online->hasCourier())
            {{ $online->courier === 'uber' ? 'Uber Direct' : 'Test courier' }}: {{ ['booking' => 'booking', 'pending' => 'finding a courier', 'pickup' => 'coming to the shop', 'pickup_complete' => 'has the food', 'dropoff' => 'nearly there', 'delivered' => 'delivered'][$online->courier_status] ?? $online->courier_status }}
            <div class="text-muted fs-12">{{ collect([$online->courier_name, $online->courier_phone, $online->courier_fee ? money($online->courier_fee) : null])->filter()->join(', ') }} @if ($online->courier_url) <a href="{{ $online->courier_url }}" target="_blank" rel="noopener noreferrer">Track</a> @endif</div>
            @if (! $earlier && in_array($online->courier_status, ['pending', 'pickup'], true)) <button type="button" class="btn btn-sm btn-text-danger px-0" x-on:click="$confirm('The courier company may charge a fee for cancelling.', () => $wire.cancelCourier({{ $online->id }}), { button: 'Cancel courier' })">Cancel courier</button> @endif
        @elseif ($earlier) {{ $online->driver?->name ?? '-' }}
        @else
            <div class="hstack flex-wrap gap-2">
                <select class="form-select form-select-sm w-auto" aria-label="Driver for {{ $order->order_no }}" x-on:change="$wire.assign({{ $online->id }}, $event.target.value)">
                    <option value="">No driver</option>
                    @foreach ($drivers as $id => $name) <option value="{{ $id }}" @selected($id === $online->driver_id)>{{ $name }}</option> @endforeach
                </select>
                @if ($courier && $online->payment_method === 'card' && $tracked->stage() !== 'out') <button type="button" class="btn btn-sm btn-light" wire:click="quoteCourier({{ $online->id }})" wire:loading.attr="disabled" wire:target="quoteCourier({{ $online->id }})">{{ $courier }}</button> @endif
                @if ($tracked->stage() === 'out') <button type="button" class="btn btn-sm btn-success" wire:click="deliver({{ $online->id }})">Delivered</button>
                @elseif ($tracked->stage() === 'ready') <button type="button" class="btn btn-sm btn-primary" wire:click="leave({{ $online->id }})">On its way</button> @endif
            </div>
            @if ($online->courier_problem) <div class="text-danger fs-12 mt-1">{{ $online->courier_problem }}</div> @endif
        @endif
    </td>
    <td class="text-wrap">{{ $tracked->payment() }}@if ($online->payment_error) <div class="text-danger fs-12">{{ $online->payment_error }}</div> @endif</td>
    <td class="text-end">{{ money($online->total_amount) }}</td>
    <td class="text-end">@if ($order) <x-ui.action icon="ri-receipt-line" label="Receipt" x-on:click="show('receipt', await $wire.receipt({{ $order->id }}))" /> @endif</td>
</tr>
