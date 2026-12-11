<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? 'Print Preview' }}</title>
    <style>
        @page {
            size: {{ $paperSize ?? 'A4' }} {{ $orientation ?? 'portrait' }};
            margin: 8mm;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 16px;
            background: #f1f5f9;
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            color: #000;
        }
        .sheet {
            margin: 0 auto 16px auto;
            background: #fff;
            padding: 10mm;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.12);
            @if (strtoupper($paperSize ?? 'A4') === 'A5')
                width: {{ ($orientation ?? 'portrait') === 'landscape' ? '210mm' : '148mm' }};
                min-height: {{ ($orientation ?? 'portrait') === 'landscape' ? '148mm' : '210mm' }};
            @else
                width: {{ ($orientation ?? 'portrait') === 'landscape' ? '297mm' : '210mm' }};
                min-height: {{ ($orientation ?? 'portrait') === 'landscape' ? '210mm' : '297mm' }};
            @endif
        }
        @media print {
            body { padding: 0; background: #fff; }
            .sheet { margin: 0; box-shadow: none; width: auto; min-height: 0; page-break-after: always; }
            .sheet:last-child { page-break-after: auto; }
        }
    </style>
    @stack('styles')
</head>
<body>
    @yield('content')
</body>
</html>
