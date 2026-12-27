<x-store.layout :$s quiet>
    <section class="hero wrap">
        <h1>{{ $s->text('headline') }}</h1>
        <p>{{ $s->text('subheadline') }}</p>
        <x-store.finder />
    </section>
    <x-store.shops :$s title="Or pick a shop" />
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(8) as $list)
            <section class="quick wrap"><div class="quick-head"><h2>{{ $list['name'] }}</h2><a href="{{ $s->link('menu') }}" wire:navigate>Whole menu</a></div>
                <div class="quick-grid">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div></section>
        @endforeach
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s />
</x-store.layout>
