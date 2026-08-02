@php
use App\Constants\ReviewRequestAssetPrintSize;
use App\Constants\ReviewRequestAssetTemplateStyle;

$meta = $asset->metadata ?? [];
$templateStyle = $meta['template_style'] ?? ReviewRequestAssetTemplateStyle::PREMIUM_CENTERED;
$printSize = $meta['print_size'] ?? 'a4';
$orientation = $meta['orientation'] ?? 'portrait';
$headline = $meta['headline'] ?? __('Review us on Google');
$message = $asset->custom_message;
$showFallbackUrl = $meta['show_fallback_url'] ?? true;
$showGoogleBadge = $meta['show_google_review_text_badge'] ?? true;
$dims = ReviewRequestAssetPrintSize::dimensions($printSize, $orientation);
$qrMm = ReviewRequestAssetPrintSize::qrSizeForOrientation($printSize, $orientation);

$isTiny = in_array($printSize, ['a6', 'card_4x6'], true);
$isSmall = in_array($printSize, ['a5', 'us_letter'], true);
$isLarge = in_array($printSize, ['a3'], true);
$isLandscape = $orientation === 'landscape';
$isTableTent = $printSize === 'table_tent';

// Monochrome palette — black, grays, white only
$cPrimary   = '#1a1a1a';
$cSecondary = '#555555';
$cMuted     = '#888888';
$cBorder    = '#cccccc';

// Typography — bumped for cleaner monochrome presence
$fsHeadline   = $isTiny ? 16 : ($isTableTent ? 18 : ($isSmall ? 22 : ($isLarge ? 36 : 26)));
$fsBadge      = $isTiny ? 11 : ($isTableTent ? 12 : ($isSmall ? 14 : ($isLarge ? 20 : 15)));
$fsMessage    = $isTiny ? 10 : ($isTableTent ? 11 : ($isSmall ? 13 : ($isLarge ? 20 : 15)));
$fsInstruction = $isTiny ? 9 : ($isSmall ? 12 : ($isLarge ? 16 : 12));
$fsLocation   = $isTiny ? 10 : ($isTableTent ? 11 : ($isSmall ? 13 : ($isLarge ? 18 : 14)));
$fsFallback   = $isTiny ? 0 : ($isSmall ? 9 : ($isLarge ? 12 : 10));
$fsPowered    = $isTiny ? 0 : ($isSmall ? 8 : ($isLarge ? 10 : 9));
$fsFallbackTableTent = $isTableTent ? 8 : $fsFallback;
$fsPoweredTableTent = $isTableTent ? 0 : $fsPowered;

// Spacing
$padMm = $isTiny ? 5 : ($isTableTent ? 6 : ($isSmall ? 10 : ($isLarge ? 16 : 12)));
$pad = $padMm . 'mm';
$gap = $isTiny ? '6px' : ($isTableTent ? '8px' : ($isSmall ? '12px' : ($isLarge ? '20px' : '14px')));

// Vertical centering
$pageHmm = 210;
if (preg_match('/^([\d.]+)mm$/', $dims['height'], $m)) {
    $pageHmm = (float) $m[1];
} elseif (preg_match('/^([\d.]+)in$/', $dims['height'], $m)) {
    $pageHmm = (float) $m[1] * 25.4;
}
$overheadMm = $isTiny ? 20 : ($isTableTent ? 25 : ($isLarge ? 60 : ($isSmall ? 44 : 42)));
if ($isLandscape) {
    $overheadMm = $isTiny ? 14 : ($isTableTent ? 14 : ($isLarge ? 30 : 24));
}
$contentMm = $qrMm + $overheadMm;
$topPadMm = max(5, ($pageHmm - $contentMm) / 2);
$topPadPt = $topPadMm / 25.4 * 72;

// Short scan URL
$scanUrlFull = $asset->scan_url;
$scanUrlShort = preg_replace('#^https?://#', '', $scanUrlFull);
$scanUrlShort = preg_replace('#/r/([a-f0-9]{8})[a-f0-9-]+#', '/r/$1', $scanUrlShort);

$badgeLabel = __('Review us on Google');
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

        html {
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            overflow: hidden;
            position: relative;
        }

        body {
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            color: {{ $cPrimary }};
            font-family: "DejaVu Sans", sans-serif;
            background: #fff;
        }

        .page-wrapper {
            position: absolute;
            top: {{ number_format($topPadPt, 1, '.', '') }}pt;
            left: 0;
            right: 0;
            padding-left: {{ $pad }};
            padding-right: {{ $pad }};
            text-align: center;
        }

        /* === Landscape two-column === */
        @if ($isLandscape)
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
            padding-right: {{ $isTableTent ? '8px' : $gap }};
        }
        .col-right {
            display: table-cell;
            vertical-align: middle;
            text-align: center;
            width: {{ $isTiny || $isTableTent ? '50%' : '48%' }};
            padding-left: {{ $isTableTent ? '8px' : $gap }};
        }
        .qr-wrap {
            width: {{ $qrMm }}mm;
            height: {{ $qrMm }}mm;
            margin: 0 auto;
        }
        @else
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

        /* === Typography === */
        .cta-headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: bold;
            line-height: 1.25;
            color: {{ $cPrimary }};
            max-width: 90%;
            margin: 0 auto {{ $gap }} auto;
        }

        .badge-pill {
            display: inline-block;
            padding: {{ $isTiny ? '3px 12px' : ($isTableTent ? '3px 12px' : ($isLarge ? '7px 24px' : '5px 16px')) }};
            border: 1.5px solid {{ $cPrimary }};
            border-radius: 6px;
            font-size: {{ $fsBadge }}px;
            font-weight: bold;
            color: {{ $cPrimary }};
            letter-spacing: 0.03em;
            max-width: 90%;
            margin-bottom: {{ $gap }};
        }

        .sub-message {
            font-size: {{ $fsMessage }}px;
            color: {{ $cSecondary }};
            max-width: {{ $isLarge ? '65%' : '85%' }};
            line-height: 1.45;
            margin: 0 auto {{ $gap }} auto;
        }

        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: {{ $cMuted }};
            max-width: 85%;
            margin: {{ $isTiny ? '3px' : '6px' }} auto 0 auto;
        }

        .fallback-url {
            font-size: {{ $fsFallbackTableTent }}px;
            color: {{ $cMuted }};
            max-width: 85%;
            line-height: 1.35;
            margin: {{ ($isTiny || $isTableTent) ? '0' : '4px' }} auto 0 auto;
            word-break: break-all;
        }

        .powered-by {
            font-size: {{ $fsPoweredTableTent }}px;
            color: #aaa;
            margin: 4px auto 0 auto;
        }

        .location-name {
            font-size: {{ $fsLocation }}px;
            font-weight: normal;
            color: {{ $cSecondary }};
            line-height: 1.25;
            max-width: 90%;
            margin: {{ $gap }} auto 0 auto;
        }

        /* === Template variants === */
        .tpl-premium .qr-wrap {
            border: 1px solid {{ $cBorder }};
            padding: {{ $isTiny ? '1.5mm' : '3mm' }};
        }

        .tpl-minimal .qr-wrap {
            border: 1px solid {{ $cBorder }};
            padding: {{ $isTiny ? '1mm' : '2mm' }};
        }

        .tpl-google .qr-wrap {
            border: 1px solid {{ $cBorder }};
            padding: {{ $isTiny ? '1mm' : '2mm' }};
        }

        .tpl-minimal .location-name { font-weight: normal; letter-spacing: 0.02em; }

        @if ($isTableTent && $isLandscape)
        .page-wrapper { top: {{ number_format(max(0, $topPadPt - 6), 1, '.', '') }}pt; }
        .col-left { width: 48%; padding-right: 6px; }
        .col-right { width: 52%; padding-left: 6px; }
        @endif

        @if ($isTiny || $isTableTent)
        .fallback-url { display: none; }
        .powered-by { display: none; }
        @endif

        @if (! $showFallbackUrl)
        .fallback-url { display: none; }
        @endif
    </style>
</head>
<body class="tpl-{{ $templateStyle === 'premium_centered' ? 'premium' : ($templateStyle === 'google_review_text' ? 'google' : 'minimal') }}">
    <div class="page-wrapper">

    @if ($isLandscape)
        <div class="content-table">
            <div class="col-left">
                @if ($showGoogleBadge)
                    <div class="badge-pill">{{ $badgeLabel }}</div>
                @endif
                @if (! $headlineIsDuplicate)
                    <div class="cta-headline">{{ $headline }}</div>
                @endif
                <div class="sub-message">{{ $message }}</div>
                <div class="location-name">{{ $asset->location->name }}</div>
            </div>
            <div class="col-right">
                @if ($qrDataUri)
                    <div class="qr-wrap">
                        <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
                    </div>
                @endif
                <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
                <div class="fallback-url">{{ $scanUrlShort }}</div>
                <div class="powered-by">{{ __('Powered by Greplio') }}</div>
            </div>
        </div>
    @else
        @if ($showGoogleBadge)
            <div class="badge-pill">{{ $badgeLabel }}</div>
        @endif
        @if (! $headlineIsDuplicate)
            <div class="cta-headline">{{ $headline }}</div>
        @endif

        <div class="sub-message">{{ $message }}</div>

        @if ($qrDataUri)
            <div class="qr-wrap">
                <img src="{{ $qrDataUri }}" alt="{{ __('Scan to leave a review') }}">
            </div>
        @endif

        <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        <div class="fallback-url">{{ $scanUrlShort }}</div>
        <div class="powered-by">{{ __('Powered by Greplio') }}</div>
        <div class="location-name">{{ $asset->location->name }}</div>
    @endif

    </div>
</body>
</html>
