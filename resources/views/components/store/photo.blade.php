@props(['item'])
@if ($item['image']) <img src="{{ $item['image'] }}" alt="" loading="lazy" {{ $attributes }}>
@else <span {{ $attributes->class(['no-photo']) }} aria-hidden="true"><i class="ri-restaurant-2-line"></i></span> @endif
