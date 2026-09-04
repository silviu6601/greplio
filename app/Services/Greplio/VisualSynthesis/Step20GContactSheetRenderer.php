<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20G — deterministic two-row contact sheet.
 *
 * @param  array<int, array{post_id: int, label: string, top_label: string, bottom_label: string, top_path: ?string, bottom_path: ?string}>  $rows
 */
final class Step20GContactSheetRenderer
{
    public function render(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required.');
        }
        $columns = max(1, count($rows));
        $cell = 430;
        $header = 110;
        $titleHeight = 40;
        $width = $columns * $cell;
        $height = $titleHeight + $header + $cell + $header + $cell + 20;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $bg = imagecolorallocate($sheet, 248, 249, 251);
        $ink = imagecolorallocate($sheet, 25, 27, 31);
        $muted = imagecolorallocate($sheet, 80, 88, 100);
        imagefill($sheet, 0, 0, $bg);
        $this->text($sheet, 'GREPLIO STEP 20G — PREMIUM ABSTRACT / BRANDED-EDITORIAL (per-location comparisons)', 16, 8, $ink, 5);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $label = mb_strimwidth((string) ($row['label'] ?? ('post '.$row['post_id'])), 0, 40, '…');
            $this->text($sheet, $label, $x + 14, $titleHeight + 8, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'], $x + 14, $titleHeight + 28, $muted, 4);
            $topY = $titleHeight + $header;
            $bottomY = $topY + $cell + $header;
            $this->text($sheet, (string) ($row['top_label'] ?? 'TOP'), $x + 14, $topY - 24, $ink, 4);
            $this->text($sheet, (string) ($row['bottom_label'] ?? 'BOTTOM'), $x + 14, $bottomY - 24, $ink, 4);
            $this->paste($sheet, (string) ($row['top_path'] ?? ''), $x, $topY, $cell);
            $this->paste($sheet, (string) ($row['bottom_path'] ?? ''), $x, $bottomY, $cell);
        }
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        imagepng($sheet, $outputPath);
        imagedestroy($sheet);

        return $outputPath;
    }

    private function paste($sheet, string $path, int $x, int $y, int $cell): void
    {
        $canvas = imagecreatetruecolor($cell, $cell);
        if ($canvas === false) {
            return;
        }
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 225, 228, 235));
        if ($path !== '' && is_file($path)) {
            $src = @imagecreatefrompng($path);
            if ($src !== false) {
                $w = imagesx($src);
                $h = imagesy($src);
                $scale = min($cell / $w, $cell / $h);
                $dw = max(1, (int) round($w * $scale));
                $dh = max(1, (int) round($h * $scale));
                imagecopyresampled($canvas, $src, (int) round(($cell - $dw) / 2), (int) round(($cell - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
                imagedestroy($src);
            }
        }
        imagecopy($sheet, $canvas, $x, $y, 0, 0, $cell, $cell);
        imagedestroy($canvas);
    }

    private function text($image, string $text, int $x, int $y, int $color, int $font): void
    {
        imagestring($image, $font, $x, $y, $text, $color);
    }
}
