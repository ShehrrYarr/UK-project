<x-store.layout :$s>
    <section class="hero">
        <div class="wrap">
            <div class="hero-text"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p></div>
            <img src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
            <div class="ticket"><h2>Hungry? Start here</h2><x-store.finder /></div>
        </div>
    </section>
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(8) as $list)
            <section class="loved wrap"><h2>{{ $list['name'] }}</h2><div class="shelf">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div>
                @if ($loop->last) <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>See all the food</a> @endif</section>
        @endforeach
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s title="Kind words" />
    <x-store.shops :$s title="Come and see us" />
</x-store.layout>
