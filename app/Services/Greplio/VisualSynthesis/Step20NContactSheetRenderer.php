<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20N — deterministic GD contact sheet (no AI call). One large image
 * per new production post; captions sit in a separate band OUTSIDE the
 * photographs (location + short topic/theme).
 */
final class Step20NContactSheetRenderer
{
    /**
     * @param  array<int, array{post_id: int, location: string, topic: string, image_path: ?string}>  $rows
     */
    public function render(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required.');
        }
        $columns = max(1, count($rows));
        $cell = 900;
        $captionBand = 120;
        $titleHeight = 54;
        $width = $columns * $cell;
        $height = $titleHeight + $captionBand + $cell + $captionBand;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $bg = imagecolorallocate($sheet, 250, 250, 252);
        $ink = imagecolorallocate($sheet, 24, 26, 30);
        $muted = imagecolorallocate($sheet, 90, 96, 108);
        imagefill($sheet, 0, 0, $bg);
        $this->text($sheet, 'GREPLIO STEP 20N — REAL M.3 PRODUCTION RUN (5 new draft posts, final images)', $titleHeight - 32, 10, $ink, 5);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $imageY = $titleHeight + $captionBand;
            $this->text($sheet, mb_strimwidth((string) ($row['location'] ?? ''), 0, 48, '…'), $x + 18, $titleHeight + 18, $ink, 5);
            $this->text($sheet, mb_strimwidth('post '.$row['post_id'].' · '.(string) ($row['topic'] ?? ''), 0, 56, '…'), $x + 18, $titleHeight + 44, $muted, 4);
            $this->text($sheet, mb_strimwidth((string) ($row['theme'] ?? ''), 0, 56, '…'), $x + 18, $titleHeight + 76, $muted, 4);
            $this->paste($sheet, (string) ($row['image_path'] ?? ''), $x, $imageY, $cell);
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
