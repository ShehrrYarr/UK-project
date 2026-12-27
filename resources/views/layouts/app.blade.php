@php($nav = app(\App\Support\Navigation::class)->build())
<!DOCTYPE html>
<html lang="en-GB" class="h-100">

<head>
    @include('layouts.head', ['brandName' => $nav['brand']])
</head>

<body>
    {{-- Kept in place while pages swap, so Herozi's sidebar and theme handlers stay attached. --}}
    @persist($nav['panel'])
        @include('layouts.header')
        @include('layouts.sidebar')
    @endpersist

    <main class="app-wrapper">
        <div class="app-container">
            @if ($nav['impersonating'])
                <div class="alert alert-warning hstack justify-content-between flex-wrap gap-2 mb-4" role="alert">
                    <span><i class="ri-spy-line me-2"></i>You are logged in as <strong>{{ $nav['user']->name }}</strong> ({{ $nav['brand'] }}).</span>
                    <form method="POST" action="{{ route('god.impersonate.exit') }}">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-warning">Exit and return to GOD Mode</button>
                    </form>
                </div>
            @endif

            {{ $slot }}
        </div>
    </main>

    <footer class="footer d-flex align-items-center text-center">
        <div class="container-fluid">
            <p class="mb-0">&copy; {{ date('Y') }} {{ $nav['brand'] }}</p>
        </div>
    </footer>

    @if ($nav['alerts'])
        {{-- Kept while pages swap, so it stays where it was put and keeps ringing. --}}
        @persist("order-alerts-{$nav['user']->id}")
            <x-order-alerts :url="$nav['alerts']" />
        @endpersist
    @endif

    @if (session('toast'))
        <div x-data x-init="usfms.toast(@js(session('toast')))"></div>
    @endif
    {!! livewire_scripts() !!}
</body>

</html>
