@props(['s', 'title' => 'Our shops'])
@if ($s->shows('shops') && $s->shops->isNotEmpty())
    <section class="shops wrap" id="shops">
        <h2>{{ $title }}</h2>
        <ul>
            @foreach ($s->shops as $shop)
                <li>
                    <h3>{{ $shop['name'] }}</h3>
                    <p>{{ collect([$shop['address'], $shop['postcode']])->filter()->implode(', ') }}</p>
                    @if ($shop['phone']) <p><a href="tel:{{ preg_replace('/[^\d+]/', '', $shop['phone']) }}">{{ $shop['phone'] }}</a></p> @endif
                    @foreach (['collection' => 'Collection', 'delivery' => 'Delivery'] as $service => $label)
                        @if ($shop[$service]['on']) <p><b>{{ $label }}:</b> <span class="{{ $shop[$service]['open'] ? 'is-open' : 'is-closed' }}">{{ $shop[$service]['text'] }}</span></p> @endif
                    @endforeach
                    <a class="shop-link" href="{{ $s->preview ? '#' : route('store.menu', ['shop' => $shop['id']]) }}">Order from here</a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
