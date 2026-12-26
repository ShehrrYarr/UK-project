<x-store.layout :$s quiet>
    <section class="hero wrap">
        <h1>{{ $s->text('headline') }}</h1>
        <p>{{ $s->text('subheadline') }}</p>
        <x-store.finder />
    </section>
    <x-store.shops :$s title="Or pick a shop" />
    <x-store.offers :$s />
    @if ($s->shows('featured') && $s->featured(8)->isNotEmpty())
        <section class="quick wrap"><div class="quick-head"><h2>Most ordered</h2><a href="{{ $s->link('menu') }}" wire:navigate>Whole menu</a></div>
            <div class="quick-grid">@foreach ($s->featured(8) as $item) <x-store.card :$item /> @endforeach</div></section>
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s />
</x-store.layout>
