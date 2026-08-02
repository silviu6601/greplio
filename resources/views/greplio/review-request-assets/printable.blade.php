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

// Palette
$cPrimary   = '#1a1a1a';
$cSecondary = '#555555';
$cMuted     = '#999999';
$cLight     = '#bbbbbb';

// Typography — premium, larger, bold location
$fsHeadline   = $isTiny ? 18 : ($isTableTent ? 20 : ($isSmall ? 24 : ($isLarge ? 42 : 28)));
$fsBadge      = $isTiny ? 10 : ($isTableTent ? 11 : ($isSmall ? 12 : ($isLarge ? 17 : 13)));
$fsMessage    = $isTiny ? 11 : ($isTableTent ? 12 : ($isSmall ? 14 : ($isLarge ? 22 : 16)));
$fsInstruction = $isTiny ? 9 : ($isSmall ? 11 : ($isLarge ? 15 : 12));
$fsLocation   = $isTiny ? 12 : ($isTableTent ? 13 : ($isSmall ? 15 : ($isLarge ? 22 : 16)));
$fsFallback   = $isTiny ? 0 : ($isSmall ? 9 : ($isLarge ? 12 : 10));
$fsPowered    = $isTiny ? 0 : ($isSmall ? 7 : ($isLarge ? 10 : 8));
$fsFallbackTt = $isTableTent ? 8 : $fsFallback;
$fsPoweredTt  = $isTableTent ? 0 : $fsPowered;

// Spacing
$padMm = $isTiny ? 5 : ($isTableTent ? 7 : ($isSmall ? 10 : ($isLarge ? 16 : 12)));
$pad = $padMm . 'mm';
$gap = $isTiny ? '5px' : ($isTableTent ? '7px' : ($isSmall ? '10px' : ($isLarge ? '18px' : '12px')));
$gapSm = $isTiny ? '3px' : ($isTableTent ? '4px' : ($isSmall ? '6px' : ($isLarge ? '10px' : '7px')));

// Centering
$pageHmm = 210;
if (preg_match('/^([\d.]+)mm$/', $dims['height'], $m)) {
    $pageHmm = (float) $m[1];
} elseif (preg_match('/^([\d.]+)in$/', $dims['height'], $m)) {
    $pageHmm = (float) $m[1] * 25.4;
}

// Overhead: text + gaps above/below QR. Landscape: QR dominates, text parallel.
$overheadMm = $isTiny ? 22 : ($isTableTent ? 28 : ($isLarge ? 65 : ($isSmall ? 48 : 44)));
if ($isLandscape) {
    $overheadMm = $isTiny ? 16 : ($isTableTent ? 16 : ($isLarge ? 32 : 26));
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
    <title>{{ $asset->location->name }}</title>
    <style>
        @page { size: {{ $dims['width'] }} {{ $dims['height'] }}; margin: 0; }
        * { margin: 0; padding: 0; box-sizing: border-box; }

        html {
            width: {{ $dims['width'] }};
            height: {{ $dims['height'] }};
            overflow: hidden;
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
            left: 0; right: 0;
            padding-left: {{ $pad }}; padding-right: {{ $pad }};
            text-align: center;
        }

        /* === Landscape columns === */
        @if ($isLandscape)
        .cols { display: table; width: 100%; table-layout: fixed; }
        .col-text {
            display: table-cell; vertical-align: middle; text-align: center;
            width: {{ $isTiny || $isTableTent ? '48%' : '50%' }};
            padding-right: {{ $isTableTent ? '6px' : $gap }};
        }
        .col-qr {
            display: table-cell; vertical-align: middle; text-align: center;
            width: {{ $isTiny || $isTableTent ? '52%' : '50%' }};
            padding-left: {{ $isTableTent ? '6px' : $gap }};
        }
        .qr-wrap { width: {{ $qrMm }}mm; height: {{ $qrMm }}mm; margin: 0 auto; }
        @else
        .cols { display: block; }
        .col-text { display: block; text-align: center; }
        .col-qr { display: block; text-align: center; margin-top: {{ $gap }}; }
        .qr-wrap {
            width: {{ $qrMm }}mm; height: {{ $qrMm }}mm;
            margin: {{ intval($qrMm * 0.04) }}px auto;
        }
        @endif

        .qr-wrap img { width: 100%; height: 100%; }

        /* === Typography === */
        .google-badge {
            font-size: {{ $fsBadge }}px;
            font-weight: normal;
            color: {{ $cLight }};
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin-bottom: {{ $gapSm }};
            max-width: 90%;
        }

        .headline {
            font-size: {{ $fsHeadline }}px;
            font-weight: bold;
            line-height: 1.2;
            color: {{ $cPrimary }};
            max-width: 92%;
            margin: 0 auto {{ $gapSm }} auto;
            overflow-wrap: break-word;
        }

        .message {
            font-size: {{ $fsMessage }}px;
            color: {{ $cSecondary }};
            max-width: {{ $isLarge ? '60%' : ($isTiny ? '90%' : '82%') }};
            line-height: 1.4;
            margin: 0 auto {{ $gap }} auto;
            overflow-wrap: break-word;
        }

        .location {
            font-size: {{ $fsLocation }}px;
            font-weight: bold;
            color: {{ $cPrimary }};
            line-height: 1.2;
            max-width: 92%;
            margin: {{ $gapSm }} auto 0 auto;
            overflow-wrap: break-word;
        }

        .instruction {
            font-size: {{ $fsInstruction }}px;
            color: {{ $cMuted }};
            max-width: 85%;
            margin: {{ $isTiny ? '3px' : '5px' }} auto 0 auto;
        }

        .fallback-url {
            font-size: {{ $fsFallbackTt }}px;
            color: {{ $cLight }};
            max-width: 85%;
            line-height: 1.3;
            margin: {{ ($isTiny || $isTableTent) ? '0' : '4px' }} auto 0 auto;
            word-break: break-all;
        }

        .powered-by {
            font-size: {{ $fsPoweredTt }}px;
            color: {{ $cLight }};
            margin: 4px auto 0 auto;
        }

        /* === QR frame variations === */
        .tpl-premium .qr-wrap {
            border: 1px solid #ddd;
            padding: {{ $isTiny ? '2mm' : '3mm' }};
        }
        .tpl-minimal .qr-wrap {
            border: 1px solid #eee;
            padding: {{ $isTiny ? '1mm' : '2mm' }};
        }
        .tpl-google .qr-wrap {
            border: 1px solid #eee;
            padding: {{ $isTiny ? '1mm' : '2mm' }};
        }

        /* Table tent fine-tune */
        @if ($isTableTent && $isLandscape)
        .page-wrapper { top: {{ number_format(max(0, $topPadPt - 8), 1, '.', '') }}pt; }
        .col-text { width: 46%; padding-right: 4px; }
        .col-qr { width: 54%; padding-left: 4px; }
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
        <div class="cols">
            <div class="col-text">
                @if ($showGoogleBadge && ! $headlineIsDuplicate)
                    <div class="google-badge">{{ $badgeLabel }}</div>
                @endif
                <div class="headline">{{ $headline }}</div>
                <div class="message">{{ $message }}</div>
                <div class="location">{{ $asset->location->name }}</div>
            </div>
            <div class="col-qr">
                @if ($qrDataUri)
                    <div class="qr-wrap"><img src="{{ $qrDataUri }}" alt="QR"></div>
                @endif
                <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
                <div class="fallback-url">{{ $scanUrlShort }}</div>
                <div class="powered-by">{{ __('Powered by Greplio') }}</div>
            </div>
        </div>
    @else
        @if ($showGoogleBadge && ! $headlineIsDuplicate)
            <div class="google-badge">{{ $badgeLabel }}</div>
        @endif
        <div class="headline">{{ $headline }}</div>
        <div class="message">{{ $message }}</div>

        @if ($qrDataUri)
            <div class="qr-wrap"><img src="{{ $qrDataUri }}" alt="QR"></div>
        @endif

        <div class="instruction">{{ __('Scan to leave honest feedback') }}</div>
        <div class="fallback-url">{{ $scanUrlShort }}</div>
        <div class="powered-by">{{ __('Powered by Greplio') }}</div>
        <div class="location">{{ $asset->location->name }}</div>
    @endif

    </div>
</body>
</html>
