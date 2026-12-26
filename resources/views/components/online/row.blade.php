@props(['online', 'late' => false, 'earlier' => false])
@php($order = $online->order)
<tr {{ $attributes }}>
    <td class="fw-medium">{{ $order?->order_no ?? '-' }}<div><x-ui.badge :color="$online->isDelivery() ? 'primary' : 'info'">{{ $online->isDelivery() ? 'Delivery' : 'Collection' }}</x-ui.badge></div></td>
    <td class="{{ $late ? 'text-danger fw-semibold' : '' }}">{{ local_time($earlier ? $online->placed_at : $online->due_at, 'H:i') }}{{ $late ? ' late' : '' }}</td>
    <td class="text-wrap">{{ $online->customer_name }}<div class="text-muted fs-12">{{ $online->customer_phone }}</div>@if ($online->isDelivery()) <div class="text-muted fs-12">{{ $online->address() }}</div> @endif</td>
    <td class="text-wrap">
        @if ($order) <x-ui.badge :color="$order->status === \App\Enums\OrderStatus::Cancelled ? 'danger' : ($order->status === \App\Enums\OrderStatus::Ready ? 'success' : 'info')">{{ Str::headline($order->status->value) }}</x-ui.badge>
        @else <x-ui.badge color="danger">{{ $online->state === \App\Enums\OnlineOrderState::Rejected ? 'Rejected' : 'Not answered' }}</x-ui.badge><div class="text-muted fs-12">{{ $online->close_reason }}</div> @endif
    </td>
    <td class="text-wrap">{{ (new \App\Support\TrackedOrder($online))->payment() }}@if ($online->payment_error) <div class="text-danger fs-12">{{ $online->payment_error }}</div> @endif</td>
    <td class="text-end">{{ money($online->total_amount) }}</td>
    <td class="text-end">@if ($order) <x-ui.action icon="ri-receipt-line" label="Receipt" x-on:click="show('receipt', await $wire.receipt({{ $order->id }}))" /> @endif</td>
</tr>
