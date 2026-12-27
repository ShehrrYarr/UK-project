@props(['s'])
<div {{ $attributes->class(['tabs']) }}>
    <div class="wrap tabs-row" role="group" aria-label="Menu sections">
        @foreach ($s->sections() as $category)
            <button type="button" data-tab="{{ $category['id'] }}" x-on:click="jump(@js($category['id']))" x-bind:aria-current="active === '{{ $category['id'] }}'">{{ $category['name'] }}</button>
        @endforeach
    </div>
</div>
