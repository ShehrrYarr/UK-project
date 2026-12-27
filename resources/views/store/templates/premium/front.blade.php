<x-store.layout :$s>
    <section class="hero">
        <img src="{{ $s->image('hero') }}" alt="" fetchpriority="high">
        <div class="wrap hero-text"><h1>{{ $s->text('headline') }}</h1><div><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div></div>
    </section>
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(5) as $list)
            <section class="selection wrap"><h2>{{ $list['name'] }}</h2>
                <div class="selection-list">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div>
                @if ($loop->last) <a class="more" href="{{ $s->link('menu') }}" wire:navigate>Read the full menu</a> @endif</section>
        @endforeach
    @endif
    @if ($s->shows('about') && $s->content['about_text'])
        <section class="story"><img src="{{ $s->image('second') }}" alt="" loading="lazy"><div><h2>{{ $s->content['about_title'] ?: $s->tenant->name }}</h2><p>{!! nl2br(e($s->content['about_text'])) !!}</p></div></section>
    @endif
    <x-store.reviews :$s title="From our guests" />
    <x-store.shops :$s title="Where to find us" />
</x-store.layout>
