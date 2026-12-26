<x-store.layout :$s>
    <section class="hero wrap">
        <div class="hero-text"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div>
        <div class="hero-photos"><img src="{{ $s->image('hero') }}" alt="" fetchpriority="high"><img src="{{ $s->image('second') }}" alt=""></div>
    </section>
    @if ($s->categories()->isNotEmpty())
        <section class="aisles wrap" aria-label="Menu sections">
            @foreach ($s->categories() as $category)
                <a href="{{ $s->link('menu') }}" wire:navigate><x-store.photo :item="$category['items']->firstWhere('image') ?? ['image' => null]" /><b>{{ $category['name'] }}</b></a>
            @endforeach
        </section>
    @endif
    <x-store.offers :$s />
    @if ($s->shows('featured') && $s->featured(6)->isNotEmpty())
        <section class="picks wrap"><h2>Popular today</h2><div class="picks-grid">@foreach ($s->featured(6) as $item) <x-store.card :$item /> @endforeach</div></section>
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s />
    <x-store.shops :$s title="Your nearest shop" />
</x-store.layout>
