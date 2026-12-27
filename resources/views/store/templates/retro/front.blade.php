<x-store.layout :$s>
    <section class="hero">
        <div class="wrap">
            <div class="sign"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div>
            <img class="plate" src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
        </div>
    </section>
    <div class="checks" aria-hidden="true"></div>
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(6) as $list)
            <section class="specials wrap"><h2>{{ $list['name'] }}</h2><div class="plates">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div>
                @if ($loop->last) <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>Open the menu</a> @endif</section>
        @endforeach
    @endif
    <x-store.about :$s />
    <x-store.reviews :$s title="Regulars say" />
    <x-store.shops :$s title="Our diners" />
</x-store.layout>
