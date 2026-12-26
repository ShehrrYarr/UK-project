@props(['s'])
@if ($s->shows('about') && $s->content['about_text'])
    <section class="about wrap">
        <img src="{{ $s->image('second') }}" alt="" loading="lazy">
        <div><h2>{{ $s->content['about_title'] ?: "About {$s->tenant->name}" }}</h2><p>{!! nl2br(e($s->content['about_text'])) !!}</p></div>
    </section>
@endif
