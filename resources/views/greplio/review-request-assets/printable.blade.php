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

// Size scale: tiny / small / normal / large
$isTiny = in_array($printSize, ['a6', 'card_4x6'], true);
$isSmall = in_array($printSize, ['a5', 'us_letter'], true);
$isLarge = in_array($printSize, ['a3'], true);

// Font sizes by scale
$fsLocation = $isTiny ? 14 : ($isSmall ? 18 : ($isLarge ? 32 : 24));
$fsHeadline = $isTiny ? 12 : ($isSmall ? 15 : ($isLarge ? 24 : 18));
$fsMessage = $isTiny ? 9 : ($isSmall ? 12 : ($isLarge ? 17 : 14));
$fsInstruction = $isTiny ? 8 : ($isSmall ? 10 : ($isLarge ? 14 : 11));
$fsBadge = $isTiny ? 9 : ($isSmall ? 11 : ($isLarge ? 16 : 13));
$fsFallback = $isTiny ? 6 : ($isSmall ? 8 : ($isLarge ? 11 : 9));
$fsPowered = $isTiny ? 5 : ($isSmall ? 6 : ($isLarge ? 9 : 7));

// Spacing
$padBody = $isTiny ? '4mm' : ($isSmall ? '6mm' : ($isLarge ? '10mm' : '8mm'));
$gap = $isTiny ? '3px' : ($isSmall ? '5px' : ($isLarge ? '10px' : '7px'));
$qrGap = $isTiny ? '4px' : ($isSmall ? '8px' : ($isLarge ? '14px' : '10px'));

// Accent bar thickness
$barH = $isTiny ? 3 : ($isSmall ? 4 : ($isLarge ? 8 : 5));
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $asset->location->name }} — {{ $headline }}</title>
    <style>
        @page {
            size: {{ $dims['width'] }} {{ $dims['height'] }};
            margin: {{ $padBody }};
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            color: #1e293b;
            font-family: DejaVu Sans, sans-serif;
            width: 100%;
            height: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            gap: {{ $gap }};
        }

        /* --- Shared --- */
        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: 700;
            color: #0f172a;
            margin: 0;
            line-height: 1.2;
            max-width: 90%;
        }

        .headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: 600;
            color: {{ $accentColor }};
            margin: 0;
            letter-spacing: 0.02em;
            max-width: 90%;
        }

        .message {
            font-size: {{ $fsMessage }}px;
            color: #475569;
            margin: 0;
            max-width: 85%;
            line-height: 1.4;
        }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: {{ $qrGap }} auto;
            flex-shrink: 0;
        }

        .qr-wrap img {
            width: 100%;
            height: 100%;
        }

        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: #64748b;
            margin: 0;
            max-width: 85%;
        }

        .fallback-url {
            font-size: {{ $fsFallback }}px;
            color: #94a3b8;
            overflow-wrap: anywhere;
            max-width: 85%;
            line-height: 1.3;
            margin: 0;
        }

        .google-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: {{ $fsBadge }}px;
            font-weight: 600;
            color: #1e293b;
            margin: 0;
        }

        .google-badge .stars {
            color: #f59e0b;
            letter-spacing: 2px;
        }

        .google-badge .stars-big {
            color: #f59e0b;
            letter-spacing: 3px;
            font-size: {{ $fsHeadline }}px;
        }

        .powered-by {
            font-size: {{ $fsPowered }}px;
            color: #cbd5e1;
            margin: 0;
        }

        /* --- Template: premium_centered --- */
        .tpl-premium {
            border-top: {{ $barH }}px solid {{ $accentColor }};
            border-bottom: {{ $barH }}px solid {{ $accentColor }};
            padding-top: {{ $padBody }};
            padding-bottom: {{ $padBody }};
        }

        .tpl-premium .accent-top-strip {
            display: none;
        }

        .tpl-premium .accent-bot-strip {
            display: none;
        }

        /* old accent bars removed — using border instead */
        .accent-bar, .accent-bar-bottom {
            display: none;
        }

        /* --- Template: google_review_text --- */
        .tpl-google .badge-row {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin: 0;
            max-width: 90%;
        }

        .tpl-google .badge-row .g-icon {
            font-size: {{ $fsHeadline + 6 }}px;
            font-weight: 700;
            color: #4285f4;
        }

        .tpl-google .badge-row .badge-text {
            font-size: {{ $fsHeadline }}px;
            font-weight: 600;
            color: #1e293b;
        }

        .tpl-google .badge-row .badge-stars {
            color: #f59e0b;
            letter-spacing: 1px;
            font-size: {{ $fsBadge }}px;
        }

        /* --- Template: minimal_clean --- */
        .tpl-minimal .location-name {
            font-weight: 300;
            letter-spacing: 0.05em;
        }

        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isTiny ? '1mm' : ($isLarge ? '5mm' : '3mm') }};
            background: {{ $accentColor }};
        }

        /* --- A3+ large format polish --- */
        {{ $isLarge ? ".qr-wrap { margin: 12px auto; } .message { max-width: 70%; }" : "" }}

        /* --- A6 tiny format squeeze --- */
        {{ $isTiny ? "body { gap: 1px; } .powered-by { display: none; }" : "" }}
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    {{-- Business name --}}
    <div class="location-name">{{ $asset->location->name }}</div>

    {{-- Google review badge (text-only, no Google logo image by default) --}}
    @if ($templateStyle === ReviewRequestAssetTemplateStyle::GOOGLE_REVIEW_TEXT && $showGoogleBadge)
        <div class="badge-row">
            <span class="g-icon">G</span>
            <span class="badge-text">{{ __('Review us on Google') }}</span>
            <span class="badge-stars">★★★★★</span>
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

    {{-- Fallback URL — hidden on tiny formats --}}
    @if ($showFallbackUrl && !$isTiny)
        <div class="fallback-url">{{ $asset->scan_url }}</div>
    @endif

    {{-- Powered by --}}
    <div class="powered-by">{{ __('Powered by Greplio') }}</div>
</body>
</html>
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
