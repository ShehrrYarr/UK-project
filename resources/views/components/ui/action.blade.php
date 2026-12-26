@props(['icon', 'label', 'color' => 'primary', 'href' => null])
@if ($href)
    <a href="{{ $href }}" wire:navigate {{ $attributes->class(["btn btn-light-{$color} icon-btn-sm"]) }} aria-label="{{ $label }}" x-data x-tooltip="{{ $label }}"><i class="{{ $icon }}"></i></a>
@else
    <button type="button" {{ $attributes->class(["btn btn-light-{$color} icon-btn-sm"]) }} aria-label="{{ $label }}" x-data x-tooltip="{{ $label }}"><i class="{{ $icon }}"></i></button>
@endif
