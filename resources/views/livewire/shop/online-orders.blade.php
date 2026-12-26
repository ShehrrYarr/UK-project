<?php

use App\Enums\{OnlineOrderState, OrderStatus, PaymentStatus};
use App\Exceptions\PosException;
use App\Livewire\Concerns\InteractsWithUi;
use App\Models\{OnlineOrder, Order};
use App\Services\OnlineOrderService;
use App\Support\Receipt;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Title('Online orders')] class extends Component
{
    use InteractsWithUi;

    /** @var array<int, int> minutes until ready, by order */
    public array $minutes = [];

    public ?int $rejecting = null;

    public string $reason = '';

    public function mount(TenantContext $context): void
    {
        abort_unless($context->tenant()->hasOnlineOrdering(), 404);
        $this->check(app(OnlineOrderService::class), $context);
    }

    /** Runs on every refresh, so orders that ran out of time disappear even without the scheduler. */
    public function check(OnlineOrderService $orders, TenantContext $context): void
    {
        $orders->tend($context->shop()->id);
    }

    public function with(TenantContext $context): array
    {
        $waiting = OnlineOrder::where('state', OnlineOrderState::Placed)->orderBy('accept_by')->get();
        foreach ($waiting as $online) {
            $this->minutes[$online->id] ??= $online->minutes;
        }

        return [
            'shop' => $context->shop(),
            'waiting' => $waiting,
            'active' => OnlineOrder::with('order')->where('state', OnlineOrderState::Accepted)
                ->whereHas('order', fn ($q) => $q->whereNotIn('status', [OrderStatus::Completed, OrderStatus::Cancelled]))->orderBy('due_at')->get(),
            'earlier' => OnlineOrder::with('order')->where('placed_at', '>=', now(tenant_timezone())->startOfDay()->utc())
                ->where(fn ($q) => $q->whereIn('state', [OnlineOrderState::Rejected, OnlineOrderState::Expired])
                    ->orWhereHas('order', fn ($q) => $q->whereIn('status', [OrderStatus::Completed, OrderStatus::Cancelled])))->latest('placed_at')->limit(30)->get(),
            'latest' => (int) $waiting->max('id'),
        ];
    }

    public function accept(int $id, OnlineOrderService $orders): void
    {
        $minutes = max(5, min(240, (int) ($this->minutes[$id] ?? 0)));
        try {
            $online = $orders->accept(OnlineOrder::findOrFail($id), Auth::guard('web')->user(), $minutes);
        } catch (PosException $e) {
            $this->toast($e->getMessage(), 'error');

            return;
        }
        unset($this->minutes[$id]);
        $online->payment_error
            ? $this->toast("Accepted as {$online->order->order_no}, but the card payment has not gone through yet. It is tried again every minute.", 'warning')
            : $this->toast("Accepted as {$online->order->order_no}. The kitchen has it.");
    }

    public function askReason(int $id): void
    {
        $this->rejecting = OnlineOrder::findOrFail($id)->id;
        $this->reason = '';
        $this->openModal('reject');
    }

    public function reject(OnlineOrderService $orders): void
    {
        $this->validate(['reason' => 'required|string|max:200'], [], ['reason' => 'reason']);
        try {
            $orders->reject(OnlineOrder::findOrFail($this->rejecting), $this->reason);
            $this->toast('Order rejected. The customer is told, and any card payment is released.');
        } catch (PosException $e) {
            $this->toast($e->getMessage(), 'error');
        }
        $this->closeModal('reject');
    }

    public function receipt(int $orderId): array
    {
        return Receipt::for(Order::findOrFail($orderId));
    }
}; ?>

<div wire:poll.5s.keep-alive="check" x-data="kitchen({{ now()->getTimestampMs() }}, {{ $shop->accept_minutes }})" data-latest="{{ $latest }}">
    <x-ui.header title="Online orders" parent="Service">
        <span wire:ignore><button type="button" class="btn" x-bind:class="sound ? 'btn-primary' : 'btn-light'" x-on:click="toggleSound()"><i class="me-1" x-bind:class="sound ? 'ri-volume-up-line' : 'ri-volume-mute-line'"></i><span x-text="sound ? 'Sound on' : 'Sound off'"></span></button></span>
    </x-ui.header>
    <div class="alert alert-danger" wire:offline>No connection. New online orders will not appear until it returns.</div>
    @if (! $shop->online_enabled) <div class="alert alert-warning">This shop does not take online orders at the moment.</div>
    @elseif ($shop->isPaused()) <div class="alert alert-warning">Online ordering is paused until {{ local_time($shop->online_paused_until, 'H:i') }}.</div> @endif

    <h5 class="mb-3">Waiting for an answer <x-ui.badge :color="$waiting->isEmpty() ? 'secondary' : 'danger'">{{ $waiting->count() }}</x-ui.badge></h5>
    <div class="row g-3 mb-4">
        @forelse ($waiting as $online)
            <div class="col-md-6 col-xxl-4" wire:key="w-{{ $online->id }}">
                <div class="card h-100 mb-0 border border-danger">
                    <div class="card-header hstack justify-content-between p-3">
                        <div><x-ui.badge :color="$online->isDelivery() ? 'primary' : 'info'">{{ $online->isDelivery() ? 'Delivery' : 'Collection' }}</x-ui.badge> <span class="fw-semibold ms-1">{{ $online->customer_name }}</span></div>
                        <span class="text-danger fw-medium">{{ max(1, (int) ceil(now()->diffInSeconds($online->accept_by) / 60)) }} min left</span>
                    </div>
                    <div class="card-body p-3 d-flex flex-column">
                        <x-online.lines :$online />
                        <div class="hstack justify-content-between fw-semibold mt-auto pt-3"><span>{{ $online->payment_method === 'card' ? 'Card approved' : 'Pays in person' }}</span><span>{{ money($online->total_amount) }}</span></div>
                        <div class="hstack gap-2 mt-3">
                            <button type="button" class="btn btn-light-danger" wire:click="askReason({{ $online->id }})">Reject</button>
                            <div class="input-group"><input type="number" class="form-control" min="5" max="240" step="5" aria-label="Minutes until {{ $online->isDelivery() ? 'delivered' : 'ready' }}" wire:model="minutes.{{ $online->id }}"><span class="input-group-text">min</span>
                                <button type="button" class="btn btn-success" wire:click="accept({{ $online->id }})" wire:loading.attr="disabled" wire:target="accept">Accept</button></div>
                        </div>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-12"><p class="text-muted mb-0">{{ $shop->auto_accept ? 'New orders are accepted automatically and go straight to the kitchen.' : 'New online orders appear here.' }}</p></div>
        @endforelse
    </div>

    <div x-data="printPreview">
        <x-ui.table title="In progress" :rows="$active" empty="Nothing in progress.">
            <x-slot:head><th>Order</th><th>Due</th><th>Customer</th><th>Kitchen</th><th>Payment</th><th class="text-end">Total</th><th></th></x-slot:head>
            @foreach ($active as $online) <x-online.row :$online :late="$online->due_at->isPast()" wire:key="a-{{ $online->id }}" /> @endforeach
        </x-ui.table>
        <x-ui.table title="Earlier today" :rows="$earlier" empty="Nothing yet today.">
            <x-slot:head><th>Order</th><th>Placed</th><th>Customer</th><th>Result</th><th>Payment</th><th class="text-end">Total</th><th></th></x-slot:head>
            @foreach ($earlier as $online) <x-online.row :$online earlier wire:key="e-{{ $online->id }}" /> @endforeach
        </x-ui.table>
        <x-print-preview />
    </div>

    <x-ui.modal id="reject" title="Reject this order" submit="reject" button="Reject order">
        <p>The customer sees your reason, so keep it friendly.</p>
        <div class="d-flex flex-wrap gap-2 mb-3">
            @foreach (['Sorry, we are too busy right now', 'Sorry, we have run out of something in your order', 'Sorry, we are closing early today'] as $text)
                <button type="button" class="btn btn-sm btn-light" x-on:click="$wire.reason = '{{ $text }}'">{{ $text }}</button>
            @endforeach
        </div>
        <x-ui.input col="" label="Reason" model="reason" maxlength="200" />
    </x-ui.modal>
</div>
