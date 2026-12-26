<x-store.layout :$s>
    <section class="hero">
        <div class="wrap">
            <div class="sign"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div>
            <img class="plate" src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
        </div>
    </section>
    <div class="checks" aria-hidden="true"></div>
    <x-store.offers :$s />
    @if ($s->shows('featured') && $s->featured(6)->isNotEmpty())
        <section class="specials wrap"><h2>House specials</h2><div class="plates">@foreach ($s->featured(6) as $item) <x-store.card :$item /> @endforeach</div>
            <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>Open the menu</a></section>
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s title="Regulars say" />
    <x-store.shops :$s title="Our diners" />
</x-store.layout>
