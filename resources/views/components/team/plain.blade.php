@props(['title'])
@php($tenant = app(\App\Tenancy\TenantContext::class)->tenant())
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} | {{ $tenant->name }}</title>
    <link rel="stylesheet" href="{{ asset('assets/css/icons.min.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/bootstrap.min.css') }}">
</head>
<body class="bg-light">
    <main class="min-vh-100 d-flex align-items-center justify-content-center p-3">
        <div class="bg-white rounded-4 shadow-sm text-center p-5" style="max-width: 460px">
            @if ($tenant->logoUrl()) <img src="{{ $tenant->logoUrl() }}" alt="{{ $tenant->name }}" class="mb-4" style="max-height: 56px"> @else <div class="fw-bold mb-4">{{ $tenant->name }}</div> @endif
            {{ $slot }}
        </div>
    </main>
</body>
</html>
