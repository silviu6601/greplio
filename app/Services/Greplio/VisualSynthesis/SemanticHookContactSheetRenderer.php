<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20E — full-width readable contact sheet.
 *
 * Rows: STEP20D FAILED (human) vs STEP20E NEW. Columns: 5 locations.
 * Labels are drawn in their own bands so they never overlap images.
 *
 * @param  array<int, array{post_id: int, label: string, old_path: ?string, new_path: ?string, mode: string, unique: string}>  $rows
 */
final class SemanticHookContactSheetRenderer
{
    public function render(array $rows, string $outputPath): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('GD extension required for contact sheet.');
        }

        $columns = max(1, count($rows));
        $cell = 420;
        $colHeader = 86;
        $rowHeader = 54;
        $titleHeight = 46;
        $width = $columns * $cell;
        $height = $titleHeight + (2 * ($rowHeader + $cell)) + 70;
        $sheet = imagecreatetruecolor($width, $height);
        if ($sheet === false) {
            throw new RuntimeException('Could not allocate contact sheet.');
        }
        $background = imagecolorallocate($sheet, 248, 249, 251);
        $ink = imagecolorallocate($sheet, 25, 27, 31);
        $accent = imagecolorallocate($sheet, 29, 78, 216);
        $muted = imagecolorallocate($sheet, 95, 102, 114);
        $bad = imagecolorallocate($sheet, 153, 27, 27);
        imagefill($sheet, 0, 0, $background);

        $this->text($sheet, 'STEP 20E — SEMANTIC-HOOK VISUAL SYSTEM (STEP20D FAILED vs STEP20E NEW)', 16, 12, $ink, 5);

        foreach (array_values($rows) as $index => $row) {
            $x = $index * $cell;
            $label = mb_strimwidth((string) ($row['label'] ?? ('post '.$row['post_id'])), 0, 34, '…');
            $this->text($sheet, $label, $x + 14, $titleHeight + 12, $ink, 5);
            $this->text($sheet, 'post '.$row['post_id'].' · '.mb_strimwidth((string) ($row['mode'] ?? ''), 0, 30, '…'), $x + 14, $titleHeight + 32, $muted, 4);
            $this->text($sheet, mb_strimwidth((string) ($row['unique'] ?? ''), 0, 68, '…'), $x + 14, $titleHeight + 50, $muted, 4);

            $oldY = $titleHeight + $colHeader;
            $newY = $oldY + $rowHeader + $cell;
            $this->text($sheet, 'STEP20D FAILED (human)', $x + 14, $oldY - 22, $bad, 4);
            $this->text($sheet, 'STEP20E NEW', $x + 14, $newY - 22, $accent, 4);
            $this->paste($sheet, (string) ($row['old_path'] ?? ''), $x, $oldY, $cell);
            $this->paste($sheet, (string) ($row['new_path'] ?? ''), $x, $newY, $cell);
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
