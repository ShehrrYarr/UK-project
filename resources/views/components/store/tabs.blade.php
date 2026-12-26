@props(['s'])
<div {{ $attributes->class(['tabs']) }}>
    <div class="wrap tabs-row" role="group" aria-label="Menu sections">
        @foreach ($s->categories() as $category)
            <button type="button" data-tab="{{ $category['id'] }}" x-on:click="jump({{ $category['id'] }})" x-bind:aria-current="active === {{ $category['id'] }}">{{ $category['name'] }}</button>
        @endforeach
    </div>
</div>
