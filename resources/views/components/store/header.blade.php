@props(['s'])
<header class="site-header">
    <div class="wrap header-row">
        <a class="logo" href="{{ $s->link('front') }}" wire:navigate>
            @if ($s->tenant->logoUrl()) <img src="{{ $s->tenant->logoUrl() }}" alt="{{ $s->tenant->name }}"> @else {{ $s->tenant->name }} @endif
        </a>
        <button type="button" class="where" x-on:click="findShop()">
            <i class="ri-map-pin-2-line" aria-hidden="true"></i>
            <span>
                @if ($s->shop) <b>{{ $s->visit->service() === 'delivery' ? 'Delivery to '.$s->visit->postcode() : 'Collection' }}</b> <span class="where-shop">{{ $s->shop->name }}</span>
                @else <b>Choose your shop</b> @endif
            </span>
        </button>
        <nav class="site-nav" aria-label="Main">
            <a href="{{ $s->link('menu') }}" wire:navigate wire:current="current">Menu</a>
        </nav>
        <a class="account-button" href="{{ $s->preview ? '#' : route('store.account') }}" aria-label="Your account"><i class="ri-user-3-line" aria-hidden="true"></i></a>
        <button type="button" class="basket-button" x-on:click="shop ? toggleBasket(true) : findShop()" aria-label="Basket">
            <i class="ri-shopping-bag-3-line" aria-hidden="true"></i><span class="basket-count" x-show="count()" x-text="count()" x-cloak></span>
        </button>
    </div>
</header>
