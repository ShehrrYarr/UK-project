<?php

use App\Enums\{OrderStatus, OrderType};
use App\Models\Order;
use App\Services\RefundService;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Kitchen')] class extends Component
{
    /** The order each step moves through. */
    private const STEPS = [OrderStatus::Pending, OrderStatus::Preparing, OrderStatus::Ready, OrderStatus::Completed];

    public function with(TenantContext $context): array
    {
        $orders = Order::with(['items', 'refunds', 'online'])
            ->where(fn ($q) => $q->whereIn('status', [OrderStatus::Pending, OrderStatus::Preparing, OrderStatus::Ready])
                ->orWhere(fn ($q) => $q->where('status', OrderStatus::Completed)->where('completed_at', '>=', now()->subHour())))
            ->orderBy('placed_at')->orderBy('id')->get();

        return [
            'columns' => [
                ['New', 'info', 'Start', $orders->where('status', OrderStatus::Pending)],
                ['Preparing', 'warning', 'Ready', $orders->where('status', OrderStatus::Preparing)],
                ['Ready', 'success', 'Served', $orders->where('status', OrderStatus::Ready)],
                ['Served', 'secondary', null, $orders->where('status', OrderStatus::Completed)->sortByDesc('completed_at')->take(8)],
            ],
            'refunded' => $orders->mapWithKeys(fn (Order $order) => [$order->id => $order->refunds->isEmpty() ? [] : RefundService::refundedQuantities($order)]),
            'latest' => (int) $orders->max('id'),
            'minutes' => $context->shop()->prep_minutes,
        ];
    }

    /** $from is what the screen showed, so two screens tapping at once move an order only one step. */
    public function move(int $id, string $from, int $by): void
    {
        DB::transaction(function () use ($id, $from, $by) {
            $order = Order::lockForUpdate()->findOrFail($id);
            $step = array_search($order->status, self::STEPS, true);
            $to = $step === false ? null : (self::STEPS[$step + ($by > 0 ? 1 : -1)] ?? null);
            if ($to === null || $order->status->value !== $from) {
                return;
            }
            $order->update(['status' => $to, 'completed_at' => $to === OrderStatus::Completed ? now() : null]);
        });
    }
}; ?>

<div wire:poll.3s.keep-alive x-data="kitchen({{ $minutes }})" data-now="{{ now()->getTimestampMs() }}" data-latest="{{ $latest }}">
    <x-ui.header title="Kitchen" parent="Service">
        <span wire:ignore><button type="button" class="btn btn-lg" x-bind:class="sound ? 'btn-primary' : 'btn-light'" x-on:click="toggleSound()"><i class="me-1" x-bind:class="sound ? 'ri-volume-up-line' : 'ri-volume-mute-line'"></i><span x-text="sound ? 'Sound on' : 'Sound off'"></span></button></span>
    </x-ui.header>
    <div class="alert alert-danger" wire:offline>No connection. New orders will not appear here. Use the paper tickets from the till.</div>

    <div class="row g-3">
        @foreach ($columns as [$name, $color, $action, $orders])
            <div class="col-md-6 col-xl-3" wire:key="col-{{ $name }}">
                <div class="hstack justify-content-between mb-3"><h5 class="mb-0">{{ $name }}</h5><x-ui.badge :$color>{{ $orders->count() }}</x-ui.badge></div>
                @foreach ($orders as $order)
                    @php($done = $order->status === \App\Enums\OrderStatus::Completed)
                    <div class="card mb-3" wire:key="o{{ $order->id }}-{{ $order->status->value }}">
                        <div class="card-header hstack justify-content-between gap-2 p-3">
                            <div>
                                <div class="fs-4 fw-bold lh-1 mb-1">{{ $order->order_no }}</div>
                                <x-ui.badge :color="['Eat-In' => 'primary', 'Takeaway' => 'info'][$order->typeLabel()] ?? 'success'">{{ $order->typeLabel() }}</x-ui.badge>
                                @if ($order->payment_status === \App\Enums\PaymentStatus::Unpaid && $order->online?->payment_method !== 'card') <x-ui.badge color="danger">Not paid</x-ui.badge> @endif
                                @if ($order->synced_at) <x-ui.badge color="warning">Paper ticket</x-ui.badge> @endif
                                @if ($order->online) <div class="fw-medium mt-1">{{ $order->online->customer_name }}, {{ $order->online->isDelivery() ? 'due' : 'ready by' }} {{ local_time($order->online->due_at, 'H:i') }}</div> @endif
                            </div>
                            @if ($done)
                                <span class="text-muted">{{ local_time($order->completed_at, 'H:i') }}</span>
                            @else
                                <span class="badge fs-5" wire:ignore data-placed="{{ $order->placed_at->getTimestampMs() }}"></span>
                            @endif
                        </div>
                        <div class="card-body p-3">
                            @foreach ($order->items->whereNull('parent_id') as $item)
                                @php($left = $item->quantity - ($refunded[$order->id][$item->id] ?? 0))
                                <div class="mb-2 {{ $left < 1 ? 'text-decoration-line-through text-muted' : '' }}">
                                    <x-kitchen.line :$item :quantity="$left < 1 ? $item->quantity : $left" />
                                    @foreach ($order->items->where('parent_id', $item->id) as $part)
                                        <div class="ps-4"><x-kitchen.line :item="$part" :quantity="intdiv($part->quantity, $item->quantity) * ($left < 1 ? $item->quantity : $left)" /></div>
                                    @endforeach
                                </div>
                            @endforeach
                            @if ($order->kitchen_notes) <div class="alert alert-warning p-2 mb-2 fw-medium">{{ $order->kitchen_notes }}</div> @endif
                            <div class="hstack gap-2 mt-3">
                                @if ($order->status !== \App\Enums\OrderStatus::Pending)
                                    <button type="button" class="btn btn-light" aria-label="Move back" wire:click="move({{ $order->id }}, '{{ $order->status->value }}', -1)" wire:loading.attr="disabled" wire:target="move"><i class="ri-arrow-go-back-line"></i></button>
                                @endif
                                @if ($action)
                                    <button type="button" class="btn btn-lg btn-{{ $color }} flex-grow-1" wire:click="move({{ $order->id }}, '{{ $order->status->value }}', 1)" wire:loading.attr="disabled" wire:target="move">{{ $action === 'Served' && $order->online ? ($order->online->isDelivery() ? 'Sent out' : 'Picked up') : $action }}</button>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
                @if ($orders->isEmpty()) <p class="text-muted text-center py-4">No orders</p> @endif
            </div>
        @endforeach
    </div>
</div>
