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

// Typography scale — CTA is primary, now gets more visual weight
$fsLocation = $isTiny ? 10 : ($isSmall ? 13 : ($isLarge ? 20 : 16));
$fsHeadline = $isTiny ? 14 : ($isSmall ? 18 : ($isLarge ? 30 : 22));
$fsBadge = $isTiny ? 10 : ($isSmall ? 12 : ($isLarge ? 18 : 14));
$fsMessage = $isTiny ? 9 : ($isSmall ? 11 : ($isLarge ? 17 : 13));
$fsInstruction = $isTiny ? 8 : ($isSmall ? 10 : ($isLarge ? 14 : 11));
$fsFallback = $isTiny ? 0 : ($isSmall ? 8 : ($isLarge ? 11 : 9));
$fsPowered = $isTiny ? 0 : ($isSmall ? 7 : ($isLarge ? 9 : 8));

// Spacing
$padMm = $isTiny ? 5 : ($isSmall ? 8 : ($isLarge ? 14 : 10));
$pad = $padMm . 'mm';
$gap = $isTiny ? '6px' : ($isSmall ? '10px' : ($isLarge ? '16px' : '12px'));
$barH = $isTiny ? 2 : ($isSmall ? 3 : ($isLarge ? 5 : 4));

// Short scan URL for display (first 8 chars of UUID)
$scanUrlFull = $asset->scan_url;
$scanUrlShort = preg_replace('#^https?://#', '', $scanUrlFull);
$scanUrlShort = preg_replace('#/r/([a-f0-9]{8})[a-f0-9-]+#', '/r/$1', $scanUrlShort);

// Badge text — never use Unicode stars
$badgeLabel = __('Review us on Google');

// Deduplicate: if badge shows same text as headline, suppress separate headline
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
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            overflow: hidden;
        }

        body {
            color: #1e293b;
            font-family: "DejaVu Sans", sans-serif;
            text-align: center;
        @if ($templateStyle === 'premium_centered')
            border-top: {{ $barH }}px solid {{ $accentColor }};
            border-bottom: {{ $barH }}px solid {{ $accentColor }};
        @endif
        }

        /* CSS table for reliable DomPDF vertical centering */
        .page-table {
            display: table;
            width: 100%;
            height: 100%;
            table-layout: fixed;
        }

        .page-cell {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            padding: {{ $pad }};
        }

    @if ($isLandscape)
        /* Landscape: two-column table */
        .content-table {
            display: table;
            width: 100%;
            table-layout: fixed;
        }
        .col-left {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            width: {{ $isTiny ? '48%' : '52%' }};
            padding-right: {{ $gap }};
        }
        .col-right {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            width: {{ $isTiny ? '52%' : '48%' }};
            padding-left: {{ $gap }};
        }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: 0 auto;
        }
    @else
        /* Portrait: stacked, centered */
        .content-table { display: block; }
        .col-left { display: block; text-align: center; }
        .col-right { display: block; text-align: center; margin-top: {{ $gap }}; }

        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: {{ intval($qrMm * 0.06) }}px auto 0 auto;
        }
    @endif

        .qr-wrap img { width: 100%; height: 100%; }

        /* --- Location name — secondary/supporting --- */
        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: normal;
            color: #64748b;
            line-height: 1.2;
            max-width: 90%;
            margin-bottom: {{ $gap }};
        }

        /* --- CTA Headline — PRIMARY, largest text --- */
        .cta-headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.2;
            max-width: 90%;
        @if ($templateStyle === 'premium_centered')
            color: {{ $accentColor }};
        @endif
        }

        /* --- Badge pill (text-only, no stars/icons) --- */
        .badge-pill {
            display: inline-block;
            padding: {{ $isTiny ? '2px 10px' : ($isLarge ? '6px 20px' : '4px 14px') }};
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
            margin-top: {{ $gap }};
        }

        /* --- Instruction --- */
        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: #94a3b8;
            max-width: 85%;
            margin-top: {{ $isTiny ? '3px' : '5px' }};
        }

        /* --- Fallback URL (short) --- */
        .fallback-url {
            font-size: {{ $fsFallback }}px;
            color: #94a3b8;
            max-width: 85%;
            line-height: 1.3;
            margin-top: {{ $isTiny ? '0' : '4px' }};
            word-break: break-all;
        }

        /* --- Powered by --- */
        .powered-by {
            font-size: {{ $fsPowered }}px;
            color: #cbd5e1;
            margin-top: 4px;
        }

        /* --- minimal_clean: subtle QR border, no frame --- */
        .tpl-minimal .qr-wrap {
            border: 1px solid #e2e8f0;
            padding: {{ $isTiny ? '1mm' : ($isLarge ? '2mm' : '2mm') }};
            background: transparent;
        }

        .tpl-minimal .location-name {
            font-weight: normal;
            letter-spacing: 0.02em;
        }

        .tpl-minimal .cta-headline {
            color: #0f172a;
        }

        /* --- google_review_text: clean pill, no G icon --- */
        .tpl-google .cta-headline {
            color: #0f172a;
        }

        /* --- Tiny format: hide extras --- */
        @if ($isTiny)
        .fallback-url { display: none; }
        .powered-by { display: none; }
        @endif

        /* --- Hidden by toggle --- */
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
                    {{-- Location — secondary/supporting --}}
                    <div class="location-name">{{ $asset->location->name }}</div>

                    {{-- Badge or CTA Headline --}}
                    @if ($showGoogleBadge)
                        <div class="badge-pill">{{ $badgeLabel }}</div>
                    @endif

                    @if (! $headlineIsDuplicate)
                        <div class="cta-headline">{{ $headline }}</div>
                    @endif

                    {{-- Sub-message --}}
                    <div class="sub-message">{{ $message }}</div>

                    {{-- Scan instruction --}}
                    <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
                </div>
                <div class="col-right">
                    @if ($qrDataUri)
                        <div class="qr-wrap">
                            <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
                        </div>
                    @endif
                    @if ($showFallbackUrl && ! $isTiny)
                        <div class="fallback-url">{{ $scanUrlShort }}</div>
                    @endif
                    @if (! $isTiny)
                        <div class="powered-by">{{ __('Powered by Greplio') }}</div>
                    @endif
                </div>
            </div>
    @else
            {{-- Portrait: stacked, centered --}}
            {{-- Location — secondary --}}
            <div class="location-name">{{ $asset->location->name }}</div>

            {{-- Badge --}}
            @if ($showGoogleBadge)
                <div class="badge-pill">{{ $badgeLabel }}</div>
            @endif

            {{-- CTA Headline --}}
            @if (! $headlineIsDuplicate)
                <div class="cta-headline">{{ $headline }}</div>
            @endif

            {{-- Sub-message --}}
            <div class="sub-message">{{ $message }}</div>

            {{-- QR --}}
            @if ($qrDataUri)
                <div class="qr-wrap">
                    <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
                </div>
            @endif

            {{-- Scan instruction --}}
            <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>

            {{-- Short URL --}}
            @if ($showFallbackUrl && ! $isTiny)
                <div class="fallback-url">{{ $scanUrlShort }}</div>
            @endif

            {{-- Powered by --}}
            @if (! $isTiny)
                <div class="powered-by">{{ __('Powered by Greplio') }}</div>
            @endif
    @endif

        </div>
    </div>
</body>
</html>
