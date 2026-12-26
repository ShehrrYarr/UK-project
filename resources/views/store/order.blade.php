@php($online = $o->online)
<x-store.layout :$s title="Your order" quiet bodyClass="is-checkout">
    <div class="wrap track" x-data="trackOrder(@js(['key' => $o->key(), 'url' => route('store.order.status', ['token' => $online->token]), 'token' => $online->token, 'sent' => $o->stage() !== 'awaiting_payment', 'finished' => $o->isFinished()]))">
        <div class="track-main">
            <p class="track-number">{{ $online->order ? "Order {$online->order->order_no}" : 'Your order' }}</p>
            <h1>{{ $o->headline() }}</h1>
            <p class="track-detail" role="status">{{ $o->detail() }}</p>

            @if ($online->courier_url && $o->stage() === 'out') <a class="btn" href="{{ $online->courier_url }}" target="_blank" rel="noopener noreferrer">See the courier on a map</a> @endif
            @if ($o->stage() === 'awaiting_payment')
                <a class="btn" href="{{ route('store.checkout') }}" wire:navigate>Back to checkout</a>
            @elseif ($o->stage() !== 'cancelled')
                <ol class="track-steps">
                    @foreach ($o->steps() as [$name, $reached]) <li @class(['reached' => $reached])>{{ $name }}</li> @endforeach
                </ol>
            @else
                <a class="btn" href="{{ route('store.menu') }}" wire:navigate>Order something else</a>
            @endif

            <section class="panel">
                <h2>{{ $online->isDelivery() ? 'Delivering to' : 'Collect from' }}</h2>
                @if ($online->isDelivery())
                    <p>{{ $online->customer_name }}<br>{{ $online->address() }}</p>
                    @if ($online->delivery_notes) <p class="hint">{{ $online->delivery_notes }}</p> @endif
                    <p>From {{ $online->shop->name }}</p>
                @else
                    <p>{{ $online->shop->name }}<br>{{ $online->shop->address }} {{ $online->shop->postcode }}</p>
                    @if ($online->shop->latitude !== null) <p><a href="https://www.google.com/maps/dir/?api=1&destination={{ $online->shop->latitude }},{{ $online->shop->longitude }}" target="_blank" rel="noopener noreferrer">Get directions</a></p> @endif
                @endif
                @if ($online->shop->phone) <p>Something not right? Call <a href="tel:{{ preg_replace('/[^+0-9]/', '', $online->shop->phone) }}">{{ $online->shop->phone }}</a></p> @endif
            </section>
        </div>

        <aside class="panel checkout-summary" aria-label="What you ordered">
            <h2>What you ordered</h2>
            <ul class="basket-lines">
                @foreach ($online->priced['lines'] as $line)
                    <li>
                        <div class="line-top"><span class="line-name">{{ $line['quantity'] }} x {{ $line['name'] }}</span><b>{{ money(\App\Support\Decimal::fromPence($line['amount'])) }}</b></div>
                        @php($extras = [...array_column($line['modifiers'], 'name'), ...array_map(fn ($part) => $part['name'].($part['modifiers'] ? ' ('.implode(', ', array_column($part['modifiers'], 'name')).')' : ''), $line['components'])])
                        @if ($extras) <p>{{ implode(', ', $extras) }}</p> @endif
                        @if ($line['notes']) <p>"{{ $line['notes'] }}"</p> @endif
                    </li>
                @endforeach
            </ul>
            <dl class="sums">
                <div><dt>Subtotal</dt><dd>{{ money($online->subtotal) }}</dd></div>
                @if ($online->priced['discount']) <div><dt>{{ $online->priced['discount_name'] }}</dt><dd>-{{ money($online->discount_amount) }}</dd></div> @endif
                @foreach ($online->priced['fees'] as $fee) <div><dt>{{ $fee['name'] }}</dt><dd>{{ money(\App\Support\Decimal::fromPence($fee['gross'])) }}</dd></div> @endforeach
                @if ($online->isDelivery() && $online->delivery_fee === '0.00') <div><dt>Delivery</dt><dd>Free</dd></div> @endif
                @if ($online->tip_amount !== '0.00') <div><dt>Driver tip</dt><dd>{{ money($online->tip_amount) }}</dd></div> @endif
                <div class="total"><dt>Total</dt><dd>{{ money(\App\Support\Decimal::fromPence($online->chargePence())) }}</dd></div>
            </dl>
            <p class="hint">{{ $o->payment() }}. Includes {{ money(\App\Support\Decimal::fromPence($online->priced['vat'])) }} VAT.</p>
        </aside>
    </div>
</x-store.layout>
