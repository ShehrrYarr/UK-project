@props(['s'])
@if ($s->shows('offers') && $s->content['offers'])
    <section class="offers wrap" aria-label="Offers">
        @foreach ($s->content['offers'] as $offer)
            <article class="offer"><h3>{{ $offer['title'] }}</h3><p>{{ $offer['text'] ?? '' }}</p>@if ($offer['code'] ?? '') <p class="code">Use code <b>{{ $offer['code'] }}</b></p> @endif</article>
        @endforeach
    </section>
@endif
