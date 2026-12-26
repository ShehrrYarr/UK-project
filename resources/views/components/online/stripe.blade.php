@props(['saved', 'webhook'])
<div class="row">
    <div class="col-xl-7">
        <form class="card" wire:submit="saveStripe">
            <div class="card-header hstack justify-content-between">
                <h5 class="card-title mb-0">Stripe <x-ui.badge :color="$saved?->is_active ? 'success' : 'secondary'">{{ $saved ? ($saved->is_active ? 'On' : 'Off') : 'Not connected' }}</x-ui.badge>
                    @if ($saved && str_contains($saved->credentials['secret_key'], '_test_')) <x-ui.badge color="warning">Test keys</x-ui.badge> @endif</h5>
                @if ($saved) <button type="button" class="btn btn-sm btn-light" wire:click="toggleStripe">{{ $saved->is_active ? 'Turn off' : 'Turn on' }}</button> @endif
            </div>
            <div class="card-body">
                <p class="text-muted">Customers pay with a card, Apple Pay or Google Pay, and the money goes straight to your own Stripe account.</p>
                @foreach (['public_key' => ['Publishable key', 'pk_live_...', 'text'], 'secret_key' => ['Secret key', 'sk_live_...', 'password'], 'webhook_secret' => ['Webhook signing secret', 'whsec_...', 'password']] as $key => [$label, $example, $type])
                    <x-ui.input col="mb-4" :label="$label" model="stripe.{{ $key }}" :type="$type" autocomplete="off" :placeholder="$saved?->masked($key) ?: $example"
                        :hint="$key === 'webhook_secret' ? 'Recommended. It makes sure an order arrives even if the customer closes the page while paying.' : ($saved ? 'Leave empty to keep the saved key.' : null)" />
                @endforeach
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="saveStripe">{{ $saved ? 'Save changes' : 'Connect Stripe' }}</button>
            </div>
        </form>
    </div>
    <div class="col-xl-5">
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Where to find these</h5></div>
            <div class="card-body">
                <ol class="ps-3 mb-4">
                    <li class="mb-2">Log in at dashboard.stripe.com and open Developers, then API keys. Copy both keys here.</li>
                    <li class="mb-2">Under Webhooks, add an endpoint with the address below and the event <code>payment_intent.amount_capturable_updated</code>.</li>
                    <li>Copy that endpoint's signing secret here.</li>
                </ol>
                <label class="form-label" for="webhook-address">Webhook address</label>
                <input id="webhook-address" class="form-control" readonly value="{{ $webhook }}" x-on:focus="$event.target.select()">
                <p class="text-muted mt-4 mb-0">A card is only reserved when the customer orders. It is charged when the shop accepts, and released if the shop rejects the order or does not answer in time.</p>
            </div>
        </div>
    </div>
</div>
