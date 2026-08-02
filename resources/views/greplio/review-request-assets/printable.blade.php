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
$qrMm = ReviewRequestAssetPrintSize::qrSizeForOrientation($printSize, $orientation);

$isTiny = in_array($printSize, ['a6', 'card_4x6'], true);
$isSmall = in_array($printSize, ['a5', 'us_letter'], true);
$isLarge = in_array($printSize, ['a3'], true);
$isLandscape = $orientation === 'landscape';
$isTableTent = $printSize === 'table_tent';
$isCard4x6 = $printSize === 'card_4x6';

// Typography scale — CTA is primary
$fsHeadline = $isTiny ? 14 : ($isTableTent ? 16 : ($isSmall ? 18 : ($isLarge ? 30 : 22)));
$fsBadge = $isTiny ? 10 : ($isTableTent ? 11 : ($isSmall ? 12 : ($isLarge ? 18 : 14)));
$fsMessage = $isTiny ? 9 : ($isTableTent ? 10 : ($isSmall ? 11 : ($isLarge ? 17 : 13)));
$fsInstruction = $isTiny ? 8 : ($isSmall ? 10 : ($isLarge ? 14 : 11));
$fsLocation = $isTiny ? 9 : ($isTableTent ? 10 : ($isSmall ? 11 : ($isLarge ? 16 : 13)));
$fsFallback = $isTiny ? 0 : ($isSmall ? 8 : ($isLarge ? 11 : 9));
$fsPowered = $isTiny ? 0 : ($isSmall ? 7 : ($isLarge ? 9 : 8));
$fsFallbackTableTent = $isTableTent ? 7 : $fsFallback;
$fsPoweredTableTent = $isTableTent ? 0 : $fsPowered;

// Spacing
$padMm = $isTiny ? 4 : ($isTableTent ? 6 : ($isSmall ? 8 : ($isLarge ? 14 : 10)));
$pad = $padMm . 'mm';
$gap = $isTiny ? '5px' : ($isTableTent ? '7px' : ($isSmall ? '10px' : ($isLarge ? '16px' : '12px')));
$barH = $isTiny ? 2 : ($isTableTent ? 2 : ($isSmall ? 3 : ($isLarge ? 5 : 4)));

// Short scan URL for display (first 8 chars of UUID)
$scanUrlFull = $asset->scan_url;
$scanUrlShort = preg_replace('#^https?://#', '', $scanUrlFull);
$scanUrlShort = preg_replace('#/r/([a-f0-9]{8})[a-f0-9-]+#', '/r/$1', $scanUrlShort);

// Badge text
$badgeLabel = __('Review us on Google');

// Deduplicate: if badge shows same text as headline, suppress headline
$headlineIsDuplicate = $showGoogleBadge && $headline === $badgeLabel;

// Hide fallback/powered-by on tiny formats and table tent
$hideFallbackUrl = $isTiny || ($isTableTent && ! $showFallbackUrl);
$hidePoweredBy = $isTiny || $isTableTent;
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
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            min-height: {{ $dims['height'] }};
            overflow: hidden;
        }

        body {
            color: #1e293b;
            font-family: "DejaVu Sans", sans-serif;
            text-align: center;
            position: relative;
        @if ($templateStyle === 'premium_centered')
            border-top: {{ $barH }}px solid {{ $accentColor }};
            border-bottom: {{ $barH }}px solid {{ $accentColor }};
        @endif
        }

        /* Absolute-position table: DomPDF-safe full-page fill */
        .page-table {
            display: table;
            position: absolute;
            top: 0;
            bottom: 0;
            left: 0;
            right: 0;
            table-layout: fixed;
            width: 100%;
            height: 100%;
        }

        .page-cell {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            padding: {{ $pad }};
        }

    @if ($isLandscape)
        /* Landscape: two-column content table */
        .content-table {
            display: table;
            width: 100%;
            table-layout: fixed;
        }
        .col-left {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            width: {{ $isTiny || $isTableTent ? '50%' : '52%' }};
            padding-right: {{ $isTableTent ? '6px' : $gap }};
        }
        .col-right {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            width: {{ $isTiny || $isTableTent ? '50%' : '48%' }};
            padding-left: {{ $isTableTent ? '6px' : $gap }};
        }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: 0 auto;
        }
    @else
        /* Portrait: stacked */
        .content-table { display: block; }
        .col-left { display: block; text-align: center; }
        .col-right { display: block; text-align: center; margin-top: {{ $gap }}; }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: {{ intval($qrMm * 0.05) }}px auto;
        }
    @endif

        .qr-wrap img { width: 100%; height: 100%; }

        /* --- CTA Headline — PRIMARY, largest text --- */
        .cta-headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: 700;
            line-height: 1.2;
            max-width: 90%;
            margin: 0 auto {{ $gap }} auto;
        @if ($templateStyle === 'premium_centered')
            color: {{ $accentColor }};
        @else
            color: #0f172a;
        @endif
        }

        /* --- Badge pill (text-only) --- */
        .badge-pill {
            display: inline-block;
            padding: {{ $isTiny ? '2px 10px' : ($isTableTent ? '2px 10px' : ($isLarge ? '6px 20px' : '4px 14px')) }};
            border: 2px solid {{ $templateStyle === 'google_review_text' ? '#e2e8f0' : $accentColor }};
            border-radius: {{ $templateStyle === 'google_review_text' ? '8px' : '20px' }};
            font-size: {{ $fsBadge }}px;
            font-weight: bold;
            color: {{ $templateStyle === 'google_review_text' ? '#1e293b' : $accentColor }};
            letter-spacing: 0.02em;
            max-width: 90%;
            margin-bottom: {{ $gap }};
        }

        /* --- Sub-message --- */
        .sub-message {
            font-size: {{ $fsMessage }}px;
            color: #64748b;
            max-width: {{ $isLarge ? '65%' : '85%' }};
            line-height: 1.4;
            margin: 0 auto {{ $gap }} auto;
        }

        /* --- Scan instruction --- */
        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: #94a3b8;
            max-width: 85%;
            margin: {{ $isTiny ? '2px' : '4px' }} auto 0 auto;
        }

        /* --- Fallback URL (short) --- */
        .fallback-url {
            font-size: {{ $fsFallbackTableTent }}px;
            color: #94a3b8;
            max-width: 85%;
            line-height: 1.3;
            margin: {{ ($isTiny || $isTableTent) ? '0' : '3px' }} auto 0 auto;
            word-break: break-all;
        }

        /* --- Powered by --- */
        .powered-by {
            font-size: {{ $fsPoweredTableTent }}px;
            color: #cbd5e1;
            margin: 3px auto 0 auto;
        }

        /* --- Location name — secondary/supporting, at bottom --- */
        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: normal;
            color: #64748b;
            line-height: 1.2;
            max-width: 90%;
            margin: {{ $gap }} auto 0 auto;
        }

        /* --- minimal_clean: subtle QR border --- */
        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isTiny ? '1mm' : '2mm' }};
            background: transparent;
        }

        .tpl-minimal .location-name {
            font-weight: normal;
            letter-spacing: 0.02em;
        }

        .tpl-minimal .cta-headline,
        .tpl-google .cta-headline {
            color: #0f172a;
        }

        @if ($isTableTent && $isLandscape)
        /* Table tent landscape: compact layout */
        .page-cell {
            padding: {{ $padMm - 1 }}mm;
        }
        .col-left {
            width: 48%;
            padding-right: 4px;
        }
        .col-right {
            width: 52%;
            padding-left: 4px;
        }
        @endif

        /* --- Tiny format: hide extras --- */
        @if ($isTiny || $isTableTent)
        .fallback-url { display: none; }
        .powered-by { display: none; }
        @endif

        /* --- User-toggle fallback URL off --- */
        @if (! $showFallbackUrl)
        .fallback-url { display: none; }
        @endif
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    <div class="page-table">
        <div class="page-cell">

    @if ($isLandscape)
            <div class="content-table">
                <div class="col-left">
                    {{-- Badge --}}
                    @if ($showGoogleBadge)
                        <div class="badge-pill">{{ $badgeLabel }}</div>
                    @endif

                    {{-- CTA Headline --}}
                    @if (! $headlineIsDuplicate)
                        <div class="cta-headline">{{ $headline }}</div>
                    @endif

                    {{-- Message --}}
                    <div class="sub-message">{{ $message }}</div>

                    {{-- Location — secondary --}}
                    <div class="location-name">{{ $asset->location->name }}</div>
                </div>
                <div class="col-right">
                    @if ($qrDataUri)
                        <div class="qr-wrap">
                            <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
                        </div>
                    @endif

                    {{-- Scan instruction --}}
                    <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>

                    <div class="fallback-url">{{ $scanUrlShort }}</div>
                    <div class="powered-by">{{ __('Powered by Greplio') }}</div>
                </div>
            </div>
    @else
            {{-- Portrait: stacked --}}
            {{-- Badge (top) --}}
            @if ($showGoogleBadge)
                <div class="badge-pill">{{ $badgeLabel }}</div>
            @endif

            {{-- CTA Headline (primary) --}}
            @if (! $headlineIsDuplicate)
                <div class="cta-headline">{{ $headline }}</div>
            @endif

            {{-- Message --}}
            <div class="sub-message">{{ $message }}</div>

            {{-- QR (centerpiece) --}}
            @if ($qrDataUri)
                <div class="qr-wrap">
                    <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
                </div>
            @endif

            {{-- Scan instruction (below QR) --}}
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>

            {{-- Fallback URL --}}
            <div class="fallback-url">{{ $scanUrlShort }}</div>

            {{-- Powered by --}}
            <div class="powered-by">{{ __('Powered by Greplio') }}</div>

            {{-- Location name — secondary, at bottom --}}
            <div class="location-name">{{ $asset->location->name }}</div>
    @endif

        </div>
    </div>
</body>
</html>
