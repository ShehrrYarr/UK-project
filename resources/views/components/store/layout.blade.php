@props(['s', 'title' => null, 'quiet' => false, 'bodyClass' => ''])
@php($version = fn (string $file) => asset($file).'?v='.filemtime(public_path($file)))
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ? "{$title} | " : '' }}{{ $s->tenant->name }}</title>
    <meta name="description" content="{{ $s->text('subheadline') }}">
    <meta property="og:title" content="{{ $s->tenant->name }}">
    <meta property="og:image" content="{{ $s->image('hero') }}">
    <meta name="theme-color" content="#ffffff">
    @if ($s->preview || $s->tenant->is_demo) <meta name="robots" content="noindex"> @endif
    <link rel="icon" href="{{ $s->tenant->logoUrl() ?? asset('assets/images/Favicon.png') }}">
    <link rel="stylesheet" href="{{ $version('assets/css/icons.min.css') }}">
    <link rel="stylesheet" href="{{ $version('assets/css/store/store.css') }}">
    <link rel="stylesheet" href="{{ $version("assets/css/store/{$s->template}.css") }}">
    <script defer src="{{ $version('assets/js/usfms/pricing.js') }}"></script>
    <script defer src="{{ $version('assets/js/store/store.js') }}"></script>
    <script defer src="{{ $version('assets/js/store/checkout.js') }}"></script>
    @livewireStyles
</head>
<body class="t-{{ $s->template }} {{ $bodyClass }}" style="{{ $s->colours() }}">
    <a class="skip" href="#main">Skip to content</a>
    <div x-data="store(@js($s->forBrowser()))" @if ($quiet) data-quiet @endif>
        @if ($s->tenant->is_demo && ! $s->preview) <p class="demo-note">Demo shop. Nothing is cooked or charged. Use made-up details: other visitors can see them. <a href="{{ url('/') }}#demo">All demo logins</a></p> @endif
        @if ($s->content['announcement']) <p class="announcement">{{ $s->content['announcement'] }}</p> @endif
        @if (! $s->preview && ! request()->routeIs('store.order') && $current = $s->visit->currentOrder())
            <a class="order-strip" href="{{ route('store.order', ['token' => $current->token]) }}" wire:navigate>{{ (new \App\Support\TrackedOrder($current))->headline() }} <u>Follow your order</u></a>
        @endif
        <x-store.header :$s />
        <main id="main">{{ $slot }}</main>
        <x-store.footer :$s />
        <x-store.picker :$s />
        @if ($s->menu) <x-store.dish /> <x-store.basket /> @endif
        <div class="added" role="status" aria-live="polite" x-text="added" x-bind:class="addedShown && 'show'"></div>
    </div>
    {!! livewire_scripts() !!}
</body>
</html>
