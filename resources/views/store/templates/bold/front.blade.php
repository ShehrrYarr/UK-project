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
    @if ($s->shows('featured') && $s->featured(5)->isNotEmpty())
        <section class="hits">
            <div class="wrap">
                <h2>The big ones</h2>
                <div class="hits-grid">@foreach ($s->featured(5) as $item) <x-store.card :$item /> @endforeach</div>
                <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>See the whole menu</a>
            </div>
        </section>
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s />
    <x-store.shops :$s title="Find us" />
</x-store.layout>
