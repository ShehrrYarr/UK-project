@props(['s', 'title' => 'What customers say'])
@if ($s->shows('reviews') && $s->reviews()->isNotEmpty())
    <section class="reviews wrap">
        <h2>{{ $title }}</h2>
        <ul>
            @foreach ($s->reviews() as $review)
                <li><p class="stars" aria-label="{{ $review->rating }} out of 5">{{ str_repeat('★', $review->rating) }}{{ str_repeat('☆', 5 - $review->rating) }}</p>
                    @if ($review->comment) <blockquote>{{ $review->comment }}</blockquote> @endif <p class="by">{{ $review->name }}, {{ $review->shop->name }}</p></li>
            @endforeach
        </ul>
        <p class="hint">{{ $s->reviewSummary() }}</p>
    </section>
@endif
