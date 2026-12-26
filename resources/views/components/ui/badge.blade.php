@props(['color' => 'secondary'])
<span {{ $attributes->class(["badge bg-{$color}-subtle text-{$color}"]) }}>{{ $slot }}</span>
