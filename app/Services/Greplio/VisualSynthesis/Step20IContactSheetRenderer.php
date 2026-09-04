<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20I — deterministic GD contact sheets (no AI call).
 *
 * Two sheets: a clean Step 20I-only sheet (one large image per location)
 * and a STEP20F / STEP20G / STEP20I SIMPLE comparison sheet per location.
 * Labels sit in separate bands; nothing is overlaid on the photographs.
 */
final class Step20IContactSheetRenderer
{
    /**
     * @param  array<int, array{post_id: int, location: string, image_path: ?string}>  $rows
     */
    public function renderSimpleOnly(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required.');
        }
        $columns = max(1, count($rows));
        $cell = 880;
        $labelBand = 78;
        $titleHeight = 54;
        $width = $columns * $cell;
        $height = $titleHeight + $labelBand + $cell + $labelBand;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $bg = imagecolorallocate($sheet, 250, 250, 252);
        $ink = imagecolorallocate($sheet, 24, 26, 30);
        $muted = imagecolorallocate($sheet, 90, 96, 108);
        imagefill($sheet, 0, 0, $bg);
        $this->text($sheet, 'GREPLIO STEP 20I — SIMPLE PROMPT EXPERIMENT (raw gpt-image-2 review candidates)', $titleHeight - 32, 10, $ink, 5);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $imageY = $titleHeight + $labelBand;
            $this->text($sheet, mb_strimwidth((string) ($row['location'] ?? ''), 0, 54, '…'), $x + 18, $titleHeight + 16, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'], $x + 18, $titleHeight + 40, $muted, 4);
            $this->paste($sheet, (string) ($row['image_path'] ?? ''), $x, $imageY, $cell);
            $this->text($sheet, 'STEP20I_SIMPLE_V1', $x + 18, $imageY + $cell + 16, $muted, 4);
            $this->text($sheet, 'post '.$row['post_id'], $x + 18, $imageY + $cell + 40, $muted, 4);
        }
        $this->save($sheet, $outputPath);

        return $outputPath;
    }

    /**
     * @param  array<int, array{post_id: int, location: string, step20f_path: ?string, step20g_path: ?string, step20i_path: ?string}>  $rows
     */
    public function renderFgiComparison(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required.');
        }
        $columns = max(1, count($rows));
        $labelBand = 250;
        $cell = 430;
        $rowBand = 34;
        $titleHeight = 54;
        $width = $labelBand + $columns * $cell;
        $height = $titleHeight + 3 * ($rowBand + $cell) + 16;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $bg = imagecolorallocate($sheet, 250, 250, 252);
        $ink = imagecolorallocate($sheet, 24, 26, 30);
        $muted = imagecolorallocate($sheet, 90, 96, 108);
        imagefill($sheet, 0, 0, $bg);
        $this->text($sheet, 'GREPLIO STEP 20I — STEP20F vs STEP20G vs STEP20I SIMPLE (per location)', $titleHeight - 32, 10, $ink, 5);
        $labels = ['STEP20F', 'STEP20G', 'STEP20I SIMPLE'];
        $pathsByLabel = [
            'STEP20F' => 'step20f_path',
            'STEP20G' => 'step20g_path',
            'STEP20I SIMPLE' => 'step20i_path',
        ];

        foreach (array_values($rows) as $index => $row) {
            $x = $labelBand + $index * $cell;
            $this->text($sheet, mb_strimwidth((string) ($row['location'] ?? ''), 0, 34, '…'), $x + 8, $titleHeight + 12, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'], $x + 8, $titleHeight + 34, $muted, 4);
            foreach ($labels as $rowIndex => $label) {
                $y = $titleHeight + $rowIndex * ($rowBand + $cell);
                $this->text($sheet, $label, 12, $y + 10, $ink, 5);
                $this->text($sheet, 'post '.$row['post_id'], 12, $y + $rowBand - 18, $muted, 4);
                $this->paste($sheet, (string) ($row[$pathsByLabel[$label]] ?? ''), $x, $y + $rowBand, $cell);
            }
        }
        $this->save($sheet, $outputPath);

        return $outputPath;
    }

    private function paste($sheet, string $path, int $x, int $y, int $cell): void
    {
        $canvas = imagecreatetruecolor($cell, $cell);
        if ($canvas === false) {
            return;
        }
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 226, 229, 236));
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

    private function save($sheet, string $outputPath): void
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        imagepng($sheet, $outputPath);
        imagedestroy($sheet);
    }
}
