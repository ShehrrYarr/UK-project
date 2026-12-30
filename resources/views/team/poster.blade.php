<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <title>Clock-in code, {{ $site->shop->name }}</title>
    <style>
        @page { size: A4; margin: 15mm }
        body { font-family: Figtree, Arial, sans-serif; text-align: center; color: #111; margin: 0; padding: 8mm }
        img { max-height: 22mm } h1 { font-size: 30pt; margin: 8mm 0 2mm } p { font-size: 15pt; margin: 2mm 0 }
        .code { width: 125mm; margin: 6mm auto } ol { display: inline-block; text-align: left; font-size: 15pt; line-height: 1.7 }
        button { font: inherit; padding: 8px 20px } @media print { button { display: none } }
    </style>
</head>
<body>
    <button type="button" onclick="print()">Print</button>
    <div>@if ($tenant->logoUrl()) <img src="{{ $tenant->logoUrl() }}" alt="{{ $tenant->name }}"> @else <p><strong>{{ $tenant->name }}</strong></p> @endif</div>
    <h1>Clock in and out here</h1>
    <p>{{ $site->shop->name }}</p>
    <div class="code">{!! \App\Support\QrCode::svg($site->url(), 'QR code for attendance') !!}</div>
    <ol><li>Open the Fryline Attendance app.</li><li>Press the big round button.</li><li>Scan this code, or hold your phone to the NFC sticker.</li></ol>
</body>
</html>
