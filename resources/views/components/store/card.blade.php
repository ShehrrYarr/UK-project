{{-- One dish as a button. The templates place the parts with their own styles. --}}
@props(['item', 'photo' => true, 'mark' => true])
<button type="button" x-on:click="open({{ $item['id'] }})" @disabled($item['sold_out']) {{ $attributes->class(['dish-card']) }}>
    @if ($photo) <x-store.photo :item="$item" class="card-photo" /> @endif
    <span class="card-text">
        @if ($mark && $list = collect(\App\Models\MenuItem::HIGHLIGHTS)->first(fn ($name, $key) => $item[$key] !== null)) <span class="mark">{{ $list }}</span> @endif
        <span class="card-name">{{ $item['name'] }}</span>
        @if ($item['description']) <span class="card-about">{{ $item['description'] }}</span> @endif
        @if ($item['sold_out']) <span class="sold">Sold out</span> @endif
    </span>
    <span class="card-price">£{{ number_format($item['takeaway'] / 100, 2) }}</span>
</button>
