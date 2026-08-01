<?php

namespace App\Constants;

class ReviewRequestAssetPrintSize
{
    public const A6 = 'a6';

    public const A5 = 'a5';

    public const A4 = 'a4';

    public const A3 = 'a3';

    public const US_LETTER = 'us_letter';

    public const CARD_4X6 = 'card_4x6';

    public const TABLE_TENT = 'table_tent';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::A6 => __('A6 (105 × 148 mm)'),
            self::A5 => __('A5 (148 × 210 mm)'),
            self::A4 => __('A4 (210 × 297 mm)'),
            self::A3 => __('A3 (297 × 420 mm)'),
            self::US_LETTER => __('US Letter (8.5 × 11 in)'),
            self::CARD_4X6 => __('Card (4 × 6 in)'),
            self::TABLE_TENT => __('Table Tent'),
        ];
    }

    /**
     * @return array{width: string, height: string}
     */
    public static function dimensions(string $size, string $orientation = 'portrait'): array
    {
        $map = [
            self::A6 => ['width' => '105mm', 'height' => '148mm'],
            self::A5 => ['width' => '148mm', 'height' => '210mm'],
            self::A4 => ['width' => '210mm', 'height' => '297mm'],
            self::A3 => ['width' => '297mm', 'height' => '420mm'],
            self::US_LETTER => ['width' => '8.5in', 'height' => '11in'],
            self::CARD_4X6 => ['width' => '4in', 'height' => '6in'],
            self::TABLE_TENT => ['width' => '148mm', 'height' => '210mm'],
        ];

        $dims = $map[$size] ?? $map[self::A4];

        if ($orientation === 'landscape') {
            return ['width' => $dims['height'], 'height' => $dims['width']];
        }

        return $dims;
    }

    /**
     * Recommended QR size in mm for each print size.
     */
    public static function qrSizeMm(string $size): int
    {
        return match ($size) {
            self::A6 => 52,
            self::CARD_4X6 => 52,
            self::TABLE_TENT => 65,
            self::A5 => 78,
            self::A4 => 105,
            self::A3 => 165,
            default => 90,
        };
    }

    /**
     * Recommended QR size in mm, orientation-aware.
     */
    public static function qrSizeForOrientation(string $size, string $orientation = 'portrait'): int
    {
        $portrait = self::qrSizeMm($size);
        if ($orientation === 'landscape') {
            return max(40, (int) round($portrait * 0.88));
        }

        return $portrait;
    }
}
