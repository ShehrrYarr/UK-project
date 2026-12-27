@props(['item'])
@if ($item->image_path) <img src="{{ asset('storage/'.$item->image_path) }}" alt="" width="44" height="44" loading="lazy" class="rounded-2 object-fit-cover flex-shrink-0">
@else <span class="avatar-item avatar rounded-2 bg-light text-muted flex-shrink-0 d-inline-flex align-items-center justify-content-center" style="width: 44px; height: 44px" aria-hidden="true"><i class="ri-restaurant-2-line"></i></span> @endif
