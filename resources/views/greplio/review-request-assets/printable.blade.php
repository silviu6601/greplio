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

// Typography scale
$fsLocation = $isTiny ? 14 : ($isSmall ? 18 : ($isLarge ? 32 : 24));
$fsHeadline = $isTiny ? 13 : ($isSmall ? 16 : ($isLarge ? 26 : 20));
$fsMessage = $isTiny ? 9 : ($isSmall ? 11 : ($isLarge ? 17 : 13));
$fsInstruction = $isTiny ? 8 : ($isSmall ? 10 : ($isLarge ? 14 : 11));
$fsBadge = $isTiny ? 10 : ($isSmall ? 12 : ($isLarge ? 18 : 14));
$fsFallback = $isTiny ? 0 : ($isSmall ? 8 : ($isLarge ? 11 : 9));
$fsPowered = $isTiny ? 0 : ($isSmall ? 7 : ($isLarge ? 9 : 8));

// Spacing
$padMm = $isTiny ? 5 : ($isSmall ? 8 : ($isLarge ? 14 : 10));
$pad = $padMm . 'mm';
$gap = $isTiny ? '10px' : ($isSmall ? '12px' : ($isLarge ? '18px' : '14px'));
$barH = $isTiny ? 3 : ($isSmall ? 4 : ($isLarge ? 8 : 5));

// Short scan URL for display (first 8 chars of UUID)
$scanUrlFull = $asset->scan_url;
$scanUrlShort = preg_replace('#^https?://#', '', $scanUrlFull);
$scanUrlShort = preg_replace('#/r/([a-f0-9]{8})[a-f0-9-]+#', '/r/$1', $scanUrlShort);

// Badge text — never use Unicode stars
$badgeLabel = __('Review us on Google');

// Deduplicate: if badge shows same text as headline, suppress headline
$headlineIsDuplicate = $showGoogleBadge && $headline === $badgeLabel;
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
            padding: {{ $pad }};
        @else
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: {{ $pad }};
            padding-top: {{ $barH + $padMm + ($isTiny ? 6 : ($isLarge ? 10 : 6)) }}mm;
            padding-bottom: {{ $barH + $padMm + ($isTiny ? 4 : ($isLarge ? 8 : 4)) }}mm;
        @endif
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
            flex-shrink: 0;
        }
        @else
        .left-col, .right-col { display: contents; }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: {{ intval($qrMm * 0.08) }}px auto;
            flex-shrink: 0;
        }
        @endif

        .qr-wrap img { width: 100%; height: 100%; }

        /* --- Location name --- */
        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            max-width: 90%;
        }

        /* --- Badge (text-only pill, no Unicode stars) --- */
        .badge-pill {
            display: inline-block;
            padding: {{ $isTiny ? '2px 10px' : ($isLarge ? '6px 20px' : '4px 14px') }};
            border: 2px solid {{ $accentColor }};
            border-radius: 20px;
            font-size: {{ $fsBadge }}px;
            font-weight: 600;
            color: {{ $accentColor }};
            letter-spacing: 0.02em;
            max-width: 90%;
        }

        /* --- google_review_text: G icon badge --- */
        .tpl-google .badge-row {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            max-width: 90%;
            padding: {{ $isTiny ? '2px 10px' : ($isLarge ? '8px 22px' : '5px 16px') }};
            border: 2px solid #e2e8f0;
            border-radius: 8px;
        }

        .tpl-google .badge-row .g-icon {
            font-size: {{ $fsBadge + 4 }}px;
            font-weight: 700;
            color: #4285f4;
        }

        .tpl-google .badge-row .badge-text {
            font-size: {{ $fsBadge }}px;
            font-weight: 600;
            color: #1e293b;
        }

        /* --- Headline --- */
        .headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: 600;
            color: {{ $accentColor }};
            letter-spacing: 0.02em;
            max-width: 90%;
        }

        /* --- Message --- */
        .message {
            font-size: {{ $fsMessage }}px;
            color: #475569;
            max-width: {{ $isLarge ? '65%' : '85%' }};
            line-height: 1.4;
        }

        /* --- Instruction --- */
        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: #64748b;
            max-width: 85%;
        }

        /* --- Fallback URL (short display) --- */
        .fallback-url {
            font-size: {{ $fsFallback }}px;
            color: #94a3b8;
            max-width: 85%;
            line-height: 1.3;
        }

        /* --- Powered by --- */
        .powered-by {
            font-size: {{ $fsPowered }}px;
            color: #94a3b8;
        }

        /* --- google_review_text template --- */
        {{-- G-icon uses plain blue 'G' character from DejaVu Sans --}}

        /* --- minimal_clean template --- */
        .tpl-minimal .location-name { font-weight: 300; letter-spacing: 0.05em; }

        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isTiny ? '1mm' : ($isLarge ? '5mm' : '3mm') }};
            background: {{ $accentColor }};
        }

        /* --- Tiny format: hide extras --- */
        @if ($isTiny)
        .fallback-url { display: none; }
        .powered-by { display: none; }
        @endif
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    <div class="left-col">
        {{-- Location name — always first --}}
        <div class="location-name">{{ $asset->location->name }}</div>

        {{-- Badge: text-only pill for premium/minimal, G-icon row for google_review_text --}}
        @if ($showGoogleBadge)
            @if ($templateStyle === ReviewRequestAssetTemplateStyle::GOOGLE_REVIEW_TEXT)
                <div class="badge-row">
                    <span class="g-icon">G</span>
                    <span class="badge-text">{{ $badgeLabel }}</span>
                </div>
            @else
                <div class="badge-pill">{{ $badgeLabel }}</div>
            @endif
        @endif

        {{-- Headline — only if different from badge text --}}
        @if (! $headlineIsDuplicate)
            <div class="headline">{{ $headline }}</div>
        @endif

        {{-- Message --}}
        <div class="message">{{ $message }}</div>

        @if ($isLandscape)
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        @endif
    </div>

    <div class="right-col">
        {{-- QR Code --}}
        @if ($qrDataUri)
            <div class="qr-wrap">
                <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
            </div>
        @endif

        {{-- Instruction below QR in portrait --}}
        @if (! $isLandscape)
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        @endif

        {{-- Shortened fallback URL --}}
        @if ($showFallbackUrl && ! $isTiny)
            <div class="fallback-url">{{ $scanUrlShort }}</div>
        @endif

        {{-- Powered by --}}
        @if (! $isTiny)
            <div class="powered-by">{{ __('Powered by Greplio') }}</div>
        @endif
    </div>
</body>
</html>
