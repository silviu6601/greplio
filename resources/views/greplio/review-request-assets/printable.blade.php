@php
use App\Constants\ReviewRequestAssetPrintSize;
use App\Constants\ReviewRequestAssetTemplateStyle;

$meta = $asset->metadata ?? [];
$templateStyle = $meta['template_style'] ?? ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED;
$printSize = $meta['print_size'] ?? 'a4';
$orientation = $meta['orientation'] ?? 'portrait';
$accentColor = $meta['accent_color'] ?? '#0d9488';
$headline = $meta['headline'] ?? __('Review us on Google');
$message = $asset->custom_message;
$showFallbackUrl = $meta['show_fallback_url'] ?? true;
$showGoogleBadge = $meta['show_google_review_text_badge'] ?? true;
$showBusinessLogo = $meta['show_business_logo'] ?? false;
$dims = ReviewRequestAssetPrintSize::dimensions($printSize, $orientation);
$qrMm = ReviewRequestAssetPrintSize::qrSizeMm($printSize);

$isTiny = in_array($printSize, ['a6', 'card_4x6'], true);
$isSmall = in_array($printSize, ['a5', 'us_letter'], true);
$isLarge = in_array($printSize, ['a3'], true);
$isLandscape = $orientation === 'landscape';

$fsLocation = $isTiny ? 14 : ($isSmall ? 18 : ($isLarge ? 32 : 24));
$fsHeadline = $isTiny ? 12 : ($isSmall ? 15 : ($isLarge ? 24 : 18));
$fsMessage = $isTiny ? 9 : ($isSmall ? 12 : ($isLarge ? 17 : 14));
$fsInstruction = $isTiny ? 8 : ($isSmall ? 10 : ($isLarge ? 14 : 11));
$fsBadge = $isTiny ? 9 : ($isSmall ? 11 : ($isLarge ? 16 : 13));
$fsFallback = $isTiny ? 6 : ($isSmall ? 8 : ($isLarge ? 11 : 9));
$fsPowered = $isTiny ? 5 : ($isSmall ? 6 : ($isLarge ? 9 : 7));

$padMm = $isTiny ? 4 : ($isSmall ? 6 : ($isLarge ? 10 : 8));
$pad = $padMm . 'mm';
$gap = $isTiny ? '3px' : ($isSmall ? '5px' : ($isLarge ? '10px' : '7px'));
$qrGap = $isTiny ? '4px' : ($isSmall ? '8px' : ($isLarge ? '14px' : '10px'));
$barH = $isTiny ? 3 : ($isSmall ? 4 : ($isLarge ? 8 : 5));

// Body padding accounts for accent border in premium style
$bodyPadTop = $padMm;
$bodyPadBottom = $padMm;
if ($templateStyle === 'premium_centered') {
    // Premium uses border for accent — pad is just padding
}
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

        html, body {
            width: 100%;
            height: 100%;
        }

        body {
            color: #1e293b;
            font-family: DejaVu Sans, sans-serif;
            text-align: center;
            display: flex;
        @if ($isLandscape)
            flex-direction: row;
            align-items: center;
            justify-content: space-evenly;
        @else
            flex-direction: column;
            align-items: center;
            justify-content: center;
        @endif
            padding: {{ $pad }};
        @if ($templateStyle === 'premium_centered')
            border-top: {{ $barH }}px solid {{ $accentColor }};
            border-bottom: {{ $barH }}px solid {{ $accentColor }};
        @endif
        }

        /* --- Landscape: two-column --- */
        @if ($isLandscape)
        .left-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: {{ $gap }};
            max-width: {{ $isTiny ? '50%' : ($isSmall ? '48%' : '45%') }};
            flex-shrink: 1;
        }

        .right-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: {{ $gap }};
            flex-shrink: 0;
        }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: 0;
            flex-shrink: 0;
        }
        @else
        .left-col, .right-col { display: contents; }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: {{ $qrGap }} auto;
            flex-shrink: 0;
        }
        @endif

        .qr-wrap img { width: 100%; height: 100%; }

        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            max-width: 90%;
        }

        .headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: 600;
            color: {{ $accentColor }};
            letter-spacing: 0.02em;
            max-width: 90%;
        }

        .message {
            font-size: {{ $fsMessage }}px;
            color: #475569;
            max-width: 85%;
            line-height: 1.4;
        }

        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: #64748b;
            max-width: 85%;
        }

        .fallback-url {
            font-size: {{ $fsFallback }}px;
            color: #94a3b8;
            overflow-wrap: anywhere;
            max-width: 85%;
            line-height: 1.3;
        }

        .google-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: {{ $fsBadge }}px;
            font-weight: 600;
            color: #1e293b;
        }

        .google-badge .stars { color: #f59e0b; letter-spacing: 2px; }

        .powered-by { font-size: {{ $fsPowered }}px; color: #cbd5e1; }

        /* --- google_review_text template --- */
        .tpl-google .badge-row {
            display: inline-flex;
            align-items: center;
            gap: 8px;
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

        /* --- minimal_clean template --- */
        .tpl-minimal .location-name { font-weight: 300; letter-spacing: 0.05em; }

        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isTiny ? '1mm' : ($isLarge ? '5mm' : '3mm') }};
            background: {{ $accentColor }};
        }

        /* --- tiny format cleanup --- */
        @if ($isTiny)
        .fallback-url, .powered-by { display: none; }
        body { gap: 1px; }
        @endif

        /* --- large format --- */
        @if ($isLarge)
        .message { max-width: 65%; }
        @endif
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    <div class="left-col">
        <div class="location-name">{{ $asset->location->name }}</div>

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

        <div class="headline">{{ $headline }}</div>
        <div class="message">{{ $message }}</div>

        @if ($isLandscape)
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        @endif
    </div>

    <div class="right-col">
        @if ($qrDataUri)
            <div class="qr-wrap">
                <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
            </div>
        @endif

        @if (! $isLandscape)
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        @endif

        @if ($showFallbackUrl && ! $isTiny)
            <div class="fallback-url">{{ $asset->scan_url }}</div>
        @endif

        @if (! $isTiny)
            <div class="powered-by">{{ __('Powered by Greplio') }}</div>
        @endif
    </div>
</body>
</html>
