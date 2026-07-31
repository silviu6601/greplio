@php
use App\Constants\ReviewRequestAssetPrintSize;
use App\Constants\ReviewRequestAssetTemplateStyle;

$meta = $asset->metadata ?? [];
$templateStyle = $meta['template_style'] ?? ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED;
$printSize = $meta['print_size'] ?? 'a4';
$orientation = $meta['orientation'] ?? 'portrait';
$accentColor = $meta['accent_color'] ?? '#0d9488'; // Greplio teal
$headline = $meta['headline'] ?? __('Review us on Google');
$message = $asset->custom_message;
$showFallbackUrl = $meta['show_fallback_url'] ?? true;
$showGoogleBadge = $meta['show_google_review_text_badge'] ?? true;
$showBusinessLogo = $meta['show_business_logo'] ?? false;
$dims = ReviewRequestAssetPrintSize::dimensions($printSize, $orientation);
$qrMm = ReviewRequestAssetPrintSize::qrSizeMm($printSize);
$isSmall = in_array($printSize, ['a6', 'card_4x6', 'table_tent'], true);
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $asset->location->name }} — {{ $headline }}</title>
    <style>
        @page {
            size: {{ $dims['width'] }} {{ $dims['height'] }};
            margin: 0;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            color: #1e293b;
            font-family: DejaVu Sans, sans-serif;
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            overflow: hidden;
        }

        /* --- Shared --- */
        .location-name {
            font-size: {{ $isSmall ? '16px' : '26px' }};
            font-weight: 700;
            color: #0f172a;
            margin-bottom: {{ $isSmall ? '4px' : '8px' }};
            line-height: 1.2;
            max-width: 90%;
        }

        .headline {
            font-size: {{ $isSmall ? '14px' : '20px' }};
            font-weight: 600;
            color: {{ $accentColor }};
            margin-bottom: {{ $isSmall ? '4px' : '10px' }};
            letter-spacing: 0.02em;
        }

        .message {
            font-size: {{ $isSmall ? '11px' : '15px' }};
            color: #475569;
            margin-bottom: {{ $isSmall ? '8px' : '18px' }};
            max-width: 85%;
            line-height: 1.4;
        }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: 0 auto {{ $isSmall ? '6px' : '14px' }};
        }

        .qr-wrap img {
            width: 100%;
            height: 100%;
        }

        .instruction {
            font-size: {{ $isSmall ? '9px' : '12px' }};
            color: #64748b;
            margin-bottom: {{ $isSmall ? '4px' : '10px' }};
        }

        .fallback-url {
            font-size: {{ $isSmall ? '7px' : '10px' }};
            color: #94a3b8;
            overflow-wrap: anywhere;
            max-width: 85%;
            line-height: 1.3;
        }

        .google-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: {{ $isSmall ? '10px' : '14px' }};
            font-weight: 600;
            color: #1e293b;
            margin-bottom: {{ $isSmall ? '4px' : '8px' }};
        }

        .google-badge .stars {
            color: #f59e0b;
            letter-spacing: 2px;
            font-size: {{ $isSmall ? '12px' : '16px' }};
        }

        .powered-by {
            font-size: {{ $isSmall ? '6px' : '8px' }};
            color: #cbd5e1;
            margin-top: {{ $isSmall ? '4px' : '8px' }};
        }

        /* --- Template: premium_centered --- */
        .tpl-premium .accent-bar {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: {{ $isSmall ? '4px' : '6px' }};
            background: {{ $accentColor }};
        }

        .tpl-premium .accent-bar-bottom {
            position: absolute;
            bottom: 0;
            left: 0;
            width: 100%;
            height: {{ $isSmall ? '4px' : '6px' }};
            background: {{ $accentColor }};
        }

        /* --- Template: google_review_text --- */
        .tpl-google .badge-row {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-bottom: {{ $isSmall ? '6px' : '12px' }};
        }

        .tpl-google .badge-row .g-icon {
            font-size: {{ $isSmall ? '20px' : '28px' }};
            font-weight: 700;
            color: #4285f4;
        }

        .tpl-google .badge-row .badge-text {
            font-size: {{ $isSmall ? '13px' : '18px' }};
            font-weight: 600;
            color: #1e293b;
        }

        .tpl-google .badge-row .stars {
            color: #f59e0b;
            letter-spacing: 1px;
            font-size: {{ $isSmall ? '10px' : '14px' }};
        }

        /* --- Template: minimal_clean --- */
        .tpl-minimal .location-name {
            font-weight: 300;
            letter-spacing: 0.05em;
        }

        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isSmall ? '2mm' : '4mm' }};
        }
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    {{-- Accent bars for premium --}}
    @if ($templateStyle === ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED)
        <div class="accent-bar"></div>
        <div class="accent-bar-bottom"></div>
    @endif

    {{-- Business name --}}
    <div class="location-name">{{ $asset->location->name }}</div>

    {{-- Google review badge (text-only, no Google logo image by default) --}}
    @if ($templateStyle === ReviewRequestAssetTemplateStyle::GOOGLE_REVIEW_TEXT && $showGoogleBadge)
        <div class="badge-row">
            <span class="g-icon">G</span>
            <span class="badge-text">{{ __('Review us on Google') }}</span>
            <span class="stars">★★★★★</span>
        </div>
    @elseif ($showGoogleBadge)
        <div class="google-badge">
            <span class="stars">★★★★★</span>
            <span>{{ __('Review us on Google') }}</span>
        </div>
    @endif

    {{-- Headline --}}
    <div class="headline">{{ $headline }}</div>

    {{-- Message --}}
    <div class="message">{{ $message }}</div>

    {{-- QR code --}}
    @if ($qrDataUri)
        <div class="qr-wrap">
            <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
        </div>
    @endif

    {{-- Instruction --}}
    <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>

    {{-- Fallback URL --}}
    @if ($showFallbackUrl && !$isSmall)
        <div class="fallback-url">{{ $asset->scan_url }}</div>
    @endif

    {{-- Powered by --}}
    <div class="powered-by">{{ __('Powered by Greplio') }}</div>
</body>
</html>
