{{-- What a TV has open all day, and its preview on the website ($preview holds the menu then). tv.js draws everything. --}}
@php($file = fn (string $path) => asset($path).'?v='.$version)
@php($fonts = ['assets/fonts/store/anton.woff2', 'assets/fonts/store/barlow-500.woff2', 'assets/fonts/store/barlow-700.woff2'])
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Fryline TV Menu</title>
    @foreach ($fonts as $font)<link rel="preload" href="{{ asset($font) }}" as="font" type="font/woff2" crossorigin>
    @endforeach
    <link rel="stylesheet" href="{{ $file('assets/css/tv.css') }}">
</head>
<body>
    <div id="stage"></div>
    <div id="offline" hidden></div>
    <noscript>This screen needs JavaScript.</noscript>
    <script>
        window.FRYLINE_TV = {!! json_encode([
            'root' => url('/'), 'version' => $version, 'menu' => $preview,
            'files' => array_merge([$file('assets/css/tv.css'), $file('assets/js/usfms/tv.js')], array_map(asset(...), $fonts)),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_THROW_ON_ERROR) !!};
    </script>
    <script src="{{ $file('assets/js/usfms/tv.js') }}"></script>
</body>
</html>
