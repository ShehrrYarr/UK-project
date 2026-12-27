<x-store.layout :$s>
    <section class="hero" style="background-image: url('{{ $s->image('hero') }}')">
        <div class="wrap"><h1>{{ $s->text('headline') }}</h1><p>{{ $s->text('subheadline') }}</p><x-store.finder /></div>
    </section>
    <x-store.offers :$s />
    @if ($s->shows('featured'))
        @foreach ($s->highlights(4) as $list)
            <section class="cuts wrap"><h2>{{ $list['name'] }}</h2>
                <div class="cuts-grid">@foreach ($list['items'] as $item) <x-store.card :$item :mark="false" /> @endforeach</div>
                @if ($loop->last) <a class="btn" href="{{ $s->link('menu') }}" wire:navigate>Full menu</a> @endif</section>
        @endforeach
    @endif
    @if ($s->shows('about') && $s->content['about_text'])
        <section class="pit" style="background-image: url('{{ $s->image('second') }}')"><div class="wrap"><div class="pit-text"><h2>{{ $s->content['about_title'] ?: $s->tenant->name }}</h2><p>{!! nl2br(e($s->content['about_text'])) !!}</p></div></div></section>
    @endif
    <x-store.reviews :$s title="Word gets around" />
    <x-store.shops :$s />
</x-store.layout>
