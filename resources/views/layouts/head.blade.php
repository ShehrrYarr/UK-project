<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="robots" content="noindex">
<title>{{ isset($title) ? $title.' | ' : '' }}{{ $brandName ?? config('app.name') }}</title>
<link rel="shortcut icon" href="{{ asset('assets/images/Favicon.png') }}">

<script src="{{ asset('assets/js/layout/'.($layoutScript ?? 'layout-default').'.js') }}"></script>
<script src="{{ asset('assets/js/layout/layout.js') }}"></script>
{{-- Herozi only closes its sidebar on a resize, so a phone would open every page with the menu over it. --}}
<script>if (innerWidth < 768.99) dispatchEvent(new Event('resize'))</script>

<link rel="stylesheet" href="{{ asset('assets/libs/choices.js/public/assets/styles/choices.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/libs/simplebar/simplebar.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/libs/air-datepicker/air-datepicker.css') }}">
<link rel="stylesheet" href="{{ asset('assets/libs/leaflet/leaflet.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/icons.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/libs/sweetalert2/sweetalert2.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}" id="bootstrap-style">
<link rel="stylesheet" href="{{ asset('assets/css/app.min.css') }}" id="app-style">
<link rel="stylesheet" href="{{ asset('assets/css/custom.min.css') }}" id="custom-style">

<script defer src="{{ asset('assets/libs/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<script defer src="{{ asset('assets/libs/simplebar/simplebar.min.js') }}"></script>
<script defer src="{{ asset('assets/libs/sweetalert2/sweetalert2.min.js') }}"></script>
<script defer src="{{ asset('assets/libs/choices.js/public/assets/scripts/choices.min.js') }}"></script>
<script defer src="{{ asset('assets/libs/air-datepicker/air-datepicker.js') }}"></script>
<script defer src="{{ asset('assets/libs/apexcharts/apexcharts.min.js') }}"></script>
<script defer src="{{ asset('assets/libs/leaflet/leaflet.js') }}"></script>
@foreach (['app', 'pricing', 'print', 'pos'] as $script)
    <script defer src="{{ asset("assets/js/usfms/{$script}.js") }}?v={{ filemtime(public_path("assets/js/usfms/{$script}.js")) }}"></script>
@endforeach
@livewireStyles
