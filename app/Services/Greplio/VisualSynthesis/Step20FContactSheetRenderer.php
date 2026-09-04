<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20F — deterministic contact sheet (five NEW images only).
 *
 * Single row, captions above each image: location, short topic, mode.
 * No AI call; source images are not altered.
 *
 * @param  array<int, array{post_id: int, label: string, topic: string, mode: string, image_path: ?string}>  $rows
 */
final class Step20FContactSheetRenderer
{
    public function render(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required for contact sheet.');
        }
        $columns = max(1, count($rows));
        $cell = 460;
        $headerHeight = 128;
        $titleHeight = 40;
        $width = $columns * $cell;
        $height = $titleHeight + $headerHeight + $cell + 60;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $background = imagecolorallocate($sheet, 248, 249, 251);
        $ink = imagecolorallocate($sheet, 25, 27, 31);
        $muted = imagecolorallocate($sheet, 80, 88, 100);
        imagefill($sheet, 0, 0, $background);

        $this->text($sheet, 'STEP 20F — REAL END-TO-END 5-LOCATION RUN (FINAL IMAGES)', 16, 10, $ink, 5);
        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $label = mb_strimwidth((string) ($row['label'] ?? ('post '.$row['post_id'])), 0, 40, '…');
            $topic = mb_strimwidth((string) ($row['topic'] ?? ''), 0, 74, '…');
            $mode = mb_strimwidth((string) ($row['mode'] ?? ''), 0, 60, '…');
            $this->text($sheet, $label, $x + 16, $titleHeight + 14, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'].' · topic: '.$topic, $x + 16, $titleHeight + 40, $muted, 4);
            $this->text($sheet, 'mode: '.$mode, $x + 16, $titleHeight + 60, $muted, 4);
            $this->paste($sheet, (string) ($row['image_path'] ?? ''), $x, $titleHeight + $headerHeight, $cell);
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
                imagecopyresampled(
                    $canvas,
                    $src,
                    (int) round(($cell - $dw) / 2),
                    (int) round(($cell - $dh) / 2),
                    0,
                    0,
                    $dw,
                    $dh,
                    $w,
                    $h,
                );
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
