<?php

use App\Exceptions\PosException;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\OnlineOrder;
use App\Services\DeliveryService;
use App\Support\ShopPulse;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** A driver's phone: only the orders given to them. */
new #[Title('Deliveries')] class extends Component
{
    use InteractsWithUi;

    public function with(TenantContext $context): array
    {
        $done = OnlineOrder::where('driver_id', Auth::guard('web')->id())->where('delivered_at', '>=', now(tenant_timezone())->startOfDay()->utc());

        return [
            'pulse' => ShopPulse::path($context->shopId()),
            'deliveries' => OnlineOrder::with(['order', 'shop', 'driver'])->where('driver_id', Auth::guard('web')->id())->inProgress()->orderBy('due_at')->get(),
            'done' => (clone $done)->count(), 'tips' => (string) (clone $done)->where('tip_refunded', false)->sum('tip_amount'),
        ];
    }

    public function leave(int $id, DeliveryService $deliveries): void
    {
        $this->move($id, $deliveries->leave(...));
    }

    public function deliver(int $id, DeliveryService $deliveries): void
    {
        $this->move($id, $deliveries->deliver(...));
    }

    private function move(int $id, Closure $step): void
    {
        try {
            $step(OnlineOrder::where('driver_id', Auth::guard('web')->id())->findOrFail($id));
        } catch (PosException $e) {
            $this->toast($e->getMessage(), 'error');
        }
    }
}; ?>

<div x-data="freshOrders(@js($pulse), 5000)">
    <x-ui.header title="Your deliveries" />
    <div class="alert alert-danger" wire:offline>No connection. New deliveries will not appear until it returns.</div>
    <div class="row g-3">
        @forelse ($deliveries as $online)
            @php($tracked = new \App\Support\TrackedOrder($online))
            <div class="col-md-6 col-xl-4" wire:key="{{ $online->id }}-{{ $tracked->stage() }}">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <div class="hstack justify-content-between mb-3">
                            <span class="fs-4 fw-bold">{{ $online->order->order_no }}</span>
                            <x-ui.badge :color="['ready' => 'success', 'out' => 'primary'][$tracked->stage()] ?? 'warning'">{{ ['ready' => 'Ready to take', 'out' => 'On its way'][$tracked->stage()] ?? 'Still cooking' }}</x-ui.badge>
                        </div>
                        <div class="fs-5 fw-semibold">{{ $online->customer_name }}</div>
                        <div class="fs-6 mb-1">{{ $online->address() }}</div>
                        @if ($online->delivery_notes) <div class="alert alert-warning p-2 my-2">{{ $online->delivery_notes }}</div> @endif
                        <div class="text-muted mb-3">Due {{ local_time($online->due_at, 'H:i') }}. {{ $online->order->payment_status === \App\Enums\PaymentStatus::Unpaid && $online->payment_method !== 'card' ? '' : 'Already paid.' }}</div>
                        @if ($online->order->payment_status === \App\Enums\PaymentStatus::Unpaid && $online->payment_method !== 'card')
                            <div class="alert alert-danger fs-5 fw-semibold p-2">Collect {{ money($online->total_amount) }}</div>
                        @endif
                        <div class="row g-2 mb-2">
                            <div class="col-6"><a class="btn btn-lg btn-light w-100" href="https://www.google.com/maps/dir/?api=1&destination={{ urlencode($online->address().', UK') }}" target="_blank" rel="noopener noreferrer"><i class="ri-map-pin-line me-1"></i>Map</a></div>
                            <div class="col-6"><a class="btn btn-lg btn-light w-100" href="tel:{{ preg_replace('/[^+0-9]/', '', $online->customer_phone) }}"><i class="ri-phone-line me-1"></i>Call</a></div>
                        </div>
                        @if ($tracked->stage() === 'out')
                            <button type="button" class="btn btn-lg btn-success w-100" x-on:click="$confirm('{{ $online->order->order_no }} has been handed over.', () => $wire.deliver({{ $online->id }}), { title: 'Delivered?', button: 'Yes, delivered', icon: 'question' })">Delivered</button>
                        @else
                            <button type="button" class="btn btn-lg btn-primary w-100" wire:click="leave({{ $online->id }})" wire:loading.attr="disabled" @disabled($tracked->stage() !== 'ready')>I have the food</button>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="col-12"><p class="text-muted text-center py-8 mb-0">Nothing to deliver right now. New orders appear here when the shop gives them to you.</p></div>
        @endforelse
    </div>
    <p class="text-muted text-center mt-4 mb-0">{{ $done }} delivered today{{ bccomp($tips, '0', 2) > 0 ? ', '.money($tips).' in tips' : '' }}.</p>
</div>
