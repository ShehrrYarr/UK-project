<?php

use App\Enums\{OrderSource, OrderStatus, PaymentStatus};
use App\Livewire\Concerns\{InteractsWithUi, WithTable};
use App\Models\Order;
use App\Support\Receipt;
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Orders')] class extends Component
{
    use InteractsWithUi, WithTable;

    #[Url(except: '')]
    public string $date = '';

    #[Url(except: '')]
    public string $payment = '';

    #[Url(except: '')]
    public string $source = '';

    #[Url(except: false)]
    public bool $review = false;

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) ? $this->date : null;

        return [
            'orders' => Order::with(['creator', 'refunds.creator'])
                ->when(trim($this->search) !== '', fn ($q) => $q->where('order_no', 'like', $this->searchTerm()))
                ->when($date, fn ($q) => $q->where('business_date', $date))
                ->when(PaymentStatus::tryFrom($this->payment), fn ($q, $status) => $q->where('payment_status', $status))
                ->when(OrderSource::tryFrom($this->source), fn ($q, $source) => $q->where('order_source', $source))
                ->when($this->review, fn ($q) => $q->whereNotNull('review_reason'))
                ->latest('placed_at')->latest('id')->paginate(25),
            'sources' => OrderSource::options(),
            'payments' => ['unpaid' => 'Not paid', 'paid' => 'Paid', 'partially_refunded' => 'Partly refunded', 'refunded' => 'Refunded'],
        ];
    }

    public function receipt(int $id): array
    {
        return Receipt::for(Order::findOrFail($id));
    }

    public function markReviewed(int $id): void
    {
        Order::findOrFail($id)->update(['review_reason' => null]);
        $this->toast('Marked as checked.');
    }
}; ?>

<div x-data="printPreview">
    <x-ui.header title="Orders" parent="Service" />
    <x-ui.table title="Orders" :rows="$orders" search="Order number" empty="No orders match.">
        <x-slot:filters>
            <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="review" wire:model.live="review"><label class="form-check-label" for="review">To check</label></div>
            <x-ui.select col="" model="source" :options="$sources" placeholder="From anywhere" live class="form-select-sm" aria-label="Ordered at" />
            <x-ui.select col="" model="payment" :options="$payments" placeholder="Any payment" live class="form-select-sm" aria-label="Payment" />
            <x-ui.date col="" model="date" live placeholder="Any date" aria-label="Date" />
        </x-slot:filters>
        <x-slot:head><th>Order</th><th>Placed</th><th>Type</th><th>Cashier</th><th>Status</th><th class="text-end">VAT</th><th class="text-end">Total</th><th></th></x-slot:head>
        @foreach ($orders as $order)
            <tr wire:key="{{ $order->id }}">
                <td class="fw-medium">{{ $order->order_no }}</td>
                <td>{{ local_time($order->placed_at) }}</td>
                <td>{{ $order->typeLabel() }}</td>
                <td>{{ $order->creator?->name ?? ($order->shift_id ? '-' : ($order->order_source === OrderSource::Kiosk ? 'Kiosk' : 'Online')) }}</td>
                <td class="text-wrap">
                    <x-ui.badge :color="$order->status === \App\Enums\OrderStatus::Cancelled ? 'danger' : 'info'">{{ $order->status === \App\Enums\OrderStatus::Waiting ? 'To pay at the counter' : Str::headline($order->status->value) }}</x-ui.badge>
                    <x-ui.badge :color="['paid' => 'success', 'unpaid' => 'danger'][$order->payment_status->value] ?? 'warning'">{{ $payments[$order->payment_status->value] }}</x-ui.badge>
                    @if ($order->synced_at) <x-ui.badge>Offline sale</x-ui.badge> @endif
                    @if ($order->review_reason) <div class="text-warning fs-12 mt-1">{{ $order->review_reason }}</div> @endif
                    @foreach ($order->refunds as $refund) <div class="text-muted fs-12 mt-1">{{ money($refund->amount) }} refunded by {{ $refund->creator?->name ?? 'someone' }}, {{ local_time($refund->created_at) }}: {{ $refund->reason }}</div> @endforeach
                    @if ($order->cancel_reason && $order->refunds->isEmpty()) <div class="text-muted fs-12 mt-1">{{ $order->cancel_reason }}</div> @endif
                </td>
                <td class="text-end">{{ money($order->vat_amount) }}</td>
                <td class="text-end">{{ money($order->total_amount) }}</td>
                <td class="text-end">
                    @if ($order->review_reason) <x-ui.action icon="ri-check-line" color="success" label="Mark as checked" wire:click="markReviewed({{ $order->id }})" /> @endif
                    <x-ui.action icon="ri-receipt-line" label="Receipt" x-on:click="show('receipt', await $wire.receipt({{ $order->id }}))" />
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="text-muted fs-12">Refunds are made at the till, under Orders, because the cash comes from its drawer.</p>
    <x-print-preview />
</div>
