@props(['title'])
{{-- A small page for a phone, reached from the QR code on a TV. --}}
<!DOCTYPE html>
<html lang="en-GB" class="h-100">
<head>
    <script>window.AUTH_LAYOUT = true;</script>
    @include('layouts.head', ['layoutScript' => 'layout-auth'])
</head>
<body>
    <main class="container py-10" style="max-width: 460px"><div class="card card-body">{{ $slot }}</div></main>
</body>
</html>
