<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20D — deterministic contact sheet (rows: old/new, columns: locations).
 *
 * Pure GD composition, no AI call. Source images are not altered.
 *
 * @param  array<int, array{post_id: int, label: string, old_path: ?string, new_path: ?string}>  $rows
 */
final class VisualContactSheetRenderer
{
    public function render(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required for contact sheet.');
        }

        $columns = count($rows);
        $cell = 320;
        $labelHeight = 34;
        $width = max(1, $columns) * $cell;
        $height = (2 * $cell) + (3 * $labelHeight);
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $background = imagecolorallocate($sheet, 245, 246, 248);
        $ink = imagecolorallocate($sheet, 30, 32, 36);
        $muted = imagecolorallocate($sheet, 110, 116, 126);
        imagefill($sheet, 0, 0, $background);

        $this->drawText($sheet, 'GREPLIO STEP 20D — TRUTH-CONSTRAINED VISUAL SYNTHESIS (OLD vs NEW)', 12, 8, $muted, 5);
        $oldY = $labelHeight;
        $this->drawText($sheet, 'OLD CURRENT IMAGE', 12, $oldY, $ink, 4);
        $newY = $labelHeight + $cell + $labelHeight;
        $this->drawText($sheet, 'NEW TRUTH-CONSTRAINED CANDIDATE', 12, $newY, $ink, 4);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $this->drawText($sheet, (string) ($row['label'] ?? ('post '.$row['post_id'])), $x + 10, 8, $ink, 5);
            $this->drawText($sheet, 'post '.$row['post_id'], $x + 10, $newY + $cell + 10, $muted, 4);
            $this->pasteImage($sheet, (string) ($row['old_path'] ?? ''), $x, $oldY + $labelHeight, $cell);
            $this->pasteImage($sheet, (string) ($row['new_path'] ?? ''), $x, $newY + $labelHeight, $cell);
        }

        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        imagepng($sheet, $outputPath);
        imagedestroy($sheet);

        return $outputPath;
    }

    private function pasteImage($sheet, string $path, int $x, int $y, int $cell): void
    {
        $canvas = imagecreatetruecolor($cell, $cell);
        if ($canvas === false) {
            return;
        }
        $box = imagecolorallocate($canvas, 226, 229, 235);
        imagefill($canvas, 0, 0, $box);

        if ($path !== '' && is_file($path)) {
            $src = @imagecreatefrompng($path);
            if ($src !== false) {
                $w = imagesx($src);
                $h = imagesy($src);
                $scale = min($cell / $w, $cell / $h);
                $dw = max(1, (int) round($w * $scale));
                $dh = max(1, (int) round($h * $scale));
                $dx = (int) round(($cell - $dw) / 2);
                $dy = (int) round(($cell - $dh) / 2);
                imagecopyresampled($canvas, $src, $dx, $dy, 0, 0, $dw, $dh, $w, $h);
                imagedestroy($src);
            } else {
                $this->drawText($canvas, 'UNREADABLE PNG', 16, (int) round($cell / 2), imagecolorallocate($canvas, 120, 30, 30), 5);
            }
        } else {
            $this->drawText($canvas, 'NO IMAGE', 20, (int) round($cell / 2), imagecolorallocate($canvas, 120, 30, 30), 5);
        }

        imagecopy($sheet, $canvas, $x, $y, 0, 0, $cell, $cell);
        imagedestroy($canvas);
    }

    private function drawText($image, string $text, int $x, int $y, int $color, int $font): void
    {
        imagestring($image, $font, $x, $y, $text, $color);
    }
}
