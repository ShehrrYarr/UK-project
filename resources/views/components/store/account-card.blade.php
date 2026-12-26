{{-- Log in, register and the password pages. --}}
@props(['s', 'title'])
<x-store.layout :$s :$title quiet bodyClass="is-checkout">
    <div class="wrap account-card">
        <h1>{{ $title }}</h1>
        @if (session('done')) <p class="good-news" role="status">{{ session('done') }}</p> @endif
        {{ $slot }}
    </div>
</x-store.layout>
