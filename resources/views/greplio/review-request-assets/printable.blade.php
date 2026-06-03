<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $asset->location->name }} Review Request</title>
    <style>
        body {
            color: #111827;
            font-family: DejaVu Sans, sans-serif;
            margin: 48px;
            text-align: center;
        }

        h1 {
            font-size: 28px;
            margin-bottom: 16px;
        }

        .message {
            font-size: 20px;
            margin-bottom: 28px;
        }

        .qr {
            margin: 0 auto 24px;
            width: 260px;
        }

        .link {
            color: #374151;
            font-size: 12px;
            overflow-wrap: anywhere;
        }
    </style>
</head>
<body>
    <h1>{{ $asset->location->name }}</h1>
    <div class="message">{{ $asset->custom_message }}</div>

    @if ($qrDataUri)
        <img class="qr" src="{{ $qrDataUri }}" alt="Review QR code">
    @endif

    <div class="link">{{ $asset->review_link }}</div>
</body>
</html>
