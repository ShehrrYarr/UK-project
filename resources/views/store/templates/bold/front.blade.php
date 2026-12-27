<x-store.layout :$s>
    <section class="hero">
        <div class="wrap">
            <h1>{{ $s->text('headline') }}</h1>
            <div class="hero-row">
                <div class="hero-order"><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div>
                <img src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
            </div>
        </div>
    </section>
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(5) as $list)
            <section class="hits">
                <div class="wrap">
                    <h2>{{ $list['name'] }}</h2>
                    <div class="hits-grid">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div>
                    @if ($loop->last) <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>See the whole menu</a> @endif
                </div>
            </section>
        @endforeach
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s />
    <x-store.shops :$s title="Find us" />
</x-store.layout>
