<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; margin: 0; padding: 40px; }
        .card { border: 2px solid #111827; border-radius: 18px; padding: 32px; text-align: center; }
        h1 { font-size: 26px; margin: 0 0 8px; }
        p { font-size: 18px; margin: 0 0 24px; color: #374151; }
        img { width: 260px; height: 260px; }
        .meta { margin-top: 24px; font-size: 12px; color: #6b7280; }
    </style>
</head>
<body>
    <div class="card">
        <h1>{{ $businessName }}</h1>
        <p>{{ $invitation }}</p>
        <img src="{{ $qrDataUri }}" alt="Review QR code">
        <div class="meta">{{ $materialTitle }} · {{ $scanUrl }}</div>
    </div>
</body>
</html>
