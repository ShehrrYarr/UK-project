@props(['s'])
@if ($s->items()->isEmpty()) <p class="wrap prose">The menu is being updated. Please check back soon.</p> @endif
