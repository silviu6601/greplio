<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { size: {{ $widthMm }}mm {{ $heightMm }}mm; margin: 0; }
        body { font-family: DejaVu Sans, sans-serif; color: #111827; margin: 0; padding: 0; }
        .sheet { box-sizing: border-box; width: 100%; height: 100%; overflow: hidden; }
        .card { border: 2px solid #111827; border-radius: 16px; padding: 8mm 6mm; text-align: center; height: 100%; box-sizing: border-box; }
        .card.business_card { display: flex; flex-direction: row; align-items: center; justify-content: space-between; text-align: left; }
        .card.poster { padding: 16mm; }
        .card.receipt_insert { border-radius: 10px; padding: 7mm; }
        .copy { flex: 1; }
        h1 { font-size: {{ $materialType === 'poster' ? '34px' : '22px' }}; margin: 0 0 3mm; }
        .invite { font-size: {{ $materialType === 'poster' ? '22px' : '15px' }}; margin: 0 0 6mm; color: #374151; }
        .qr { display: inline-block; }
        .qr img { width: {{ $materialType === 'poster' ? '70mm' : ($materialType === 'table_tent' ? '52mm' : '34mm') }}; height: auto; }
        .meta { margin-top: 4mm; font-size: 8px; color: #6b7280; }
        .table_tent .qr { margin: 0 auto; }
        .table_tent .fold { margin: 4mm auto 0; width: 100%; border-top: 1px dashed #9ca3af; text-align: center; font-size: 9px; color: #9ca3af; padding-top: 1mm; }
    </style>
</head>
<body>
    <div class="card {{ $materialType }}">
        @if ($materialType === 'business_card')
            <div class="copy">
                <h1>{{ $businessName }}</h1>
                <p class="invite">{{ $invitation }}</p>
                <div class="meta">{{ $materialTitle }} · {{ $scanUrl }}</div>
            </div>
            <div class="qr"><img src="{{ $qrDataUri }}" alt="Review QR code"></div>
        @elseif ($materialType === 'table_tent')
            <h1>{{ $businessName }}</h1>
            <p class="invite">{{ $invitation }}</p>
            <div class="qr"><img src="{{ $qrDataUri }}" alt="Review QR code"></div>
            <div class="fold">Fold line · place on table or counter</div>
            <div class="meta">{{ $scanUrl }}</div>
        @elseif ($materialType === 'poster')
            <h1>{{ $businessName }}</h1>
            <p class="invite">{{ $invitation }}</p>
            <div class="qr"><img src="{{ $qrDataUri }}" alt="Review QR code"></div>
            <div class="meta">Scan the code to leave a review · {{ $scanUrl }}</div>
        @else
            <h1>{{ $businessName }}</h1>
            <p class="invite">{{ $invitation }}</p>
            <div class="qr"><img src="{{ $qrDataUri }}" alt="Review QR code"></div>
            <div class="meta">Thank you · {{ $scanUrl }}</div>
        @endif
    </div>
</body>
</html>
