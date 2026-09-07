<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20M — deterministic GD contact sheets (no AI call).
 *
 * Two sheets: a clean Step 20M-only sheet (one large image per location)
 * and the STEP20I SIMPLE vs STEP20K SAFE FOCUS vs STEP20L FULL MEANING vs
 * STEP20M CATEGORY + THEME comparison per location. Labels sit in separate
 * bands; nothing is overlaid on the photographs.
 */
final class Step20MContactSheetRenderer
{
    /**
     * @param  array<int, array{post_id: int, location: string, image_path: ?string}>  $rows
     */
    public function renderStep20mOnly(array $rows, string $outputPath): string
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
        $this->text($sheet, 'GREPLIO STEP 20M — CATEGORY + POST THEME EXPERIMENT (raw gpt-image-2 review candidates)', $titleHeight - 32, 10, $ink, 5);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $imageY = $titleHeight + $labelBand;
            $this->text($sheet, mb_strimwidth((string) ($row['location'] ?? ''), 0, 54, '…'), $x + 18, $titleHeight + 16, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'], $x + 18, $titleHeight + 40, $muted, 4);
            $this->paste($sheet, (string) ($row['image_path'] ?? ''), $x, $imageY, $cell);
        }
        $this->save($sheet, $outputPath);

        return $outputPath;
    }

    /**
     * @param  array<int, array{post_id: int, location: string, step20i_path: ?string, step20k_path: ?string, step20l_path: ?string, step20m_path: ?string}>  $rows
     */
    public function renderIklmComparison(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required.');
        }
        $columns = max(1, count($rows));
        $labelBand = 250;
        $cell = 560;
        $rowBand = 34;
        $titleHeight = 54;
        $width = $labelBand + $columns * $cell;
        $height = $titleHeight + 4 * ($rowBand + $cell) + 16;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $bg = imagecolorallocate($sheet, 250, 250, 252);
        $ink = imagecolorallocate($sheet, 24, 26, 30);
        $muted = imagecolorallocate($sheet, 90, 96, 108);
        imagefill($sheet, 0, 0, $bg);
        $this->text($sheet, 'GREPLIO STEP 20M — STEP20I SIMPLE vs STEP20K SAFE FOCUS vs STEP20L FULL MEANING vs STEP20M CATEGORY + THEME (per location)', $titleHeight - 32, 10, $ink, 5);

        $labelRows = [
            'STEP20I SIMPLE' => 'step20i_path',
            'STEP20K SAFE FOCUS' => 'step20k_path',
            'STEP20L FULL MEANING' => 'step20l_path',
            'STEP20M CATEGORY + THEME' => 'step20m_path',
        ];

        foreach (array_values($rows) as $index => $row) {
            $x = $labelBand + $index * $cell;
            $this->text($sheet, mb_strimwidth((string) ($row['location'] ?? ''), 0, 44, '…'), $x + 8, $titleHeight + 12, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'], $x + 8, $titleHeight + 34, $muted, 4);
            $rowIndex = 0;
            foreach ($labelRows as $label => $pathKey) {
                $y = $titleHeight + $rowIndex * ($rowBand + $cell);
                $this->text($sheet, $label, 12, $y + 10, $ink, 5);
                $this->text($sheet, 'post '.$row['post_id'], 12, $y + $rowBand - 18, $muted, 4);
                $this->paste($sheet, (string) ($row[$pathKey] ?? ''), $x, $y + $rowBand, $cell);
                $rowIndex++;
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
