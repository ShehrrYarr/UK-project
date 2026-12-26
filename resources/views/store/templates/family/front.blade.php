<x-store.layout :$s>
    <section class="hero">
        <div class="wrap">
            <div class="hero-text"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p></div>
            <img src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
            <div class="ticket"><h2>Hungry? Start here</h2><x-store.finder /></div>
        </div>
    </section>
    <x-store.offers :$s />
    @if ($s->shows('featured') && $s->featured(8)->isNotEmpty())
        <section class="loved wrap"><h2>Everyone's favourites</h2><div class="shelf">@foreach ($s->featured(8) as $item) <x-store.card :$item /> @endforeach</div>
            <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>See all the food</a></section>
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s title="Kind words" />
    <x-store.shops :$s title="Come and see us" />
</x-store.layout>
