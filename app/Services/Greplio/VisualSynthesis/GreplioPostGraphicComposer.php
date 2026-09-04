<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Step 20G — deterministic graphic compositor.
 *
 * Overlays typography (headline, optional business name, brand-color accent
 * line) onto an AI background WITHOUT any AI call. Real uploaded logos only;
 * when no logo exists none is created. Outputs two 1024x1024 PNG versions:
 * A (no text) and B (headline where appropriate) plus provenance records.
 *
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
final class GreplioPostGraphicComposer
{
    public function compose(string $backgroundPath, array $options): array
    {
        if (! is_file($backgroundPath)) {
            throw new RuntimeException('background_image_missing');
        }
        $font = $this->fontPath();
        $headline = trim((string) ($options['headline'] ?? ''));
        $businessName = trim((string) ($options['business_name'] ?? ''));
        $layout = strtoupper((string) ($options['text_safe_area'] ?? 'BOTTOM'));
        $accentHex = (string) ($options['accent_hex'] ?? '#C9A227');
        $disk = Storage::disk('public');
        $stamp = date('Y/m/d');
        $uuid = (string) Str::uuid();

        $pathA = 'google-posts/'.$stamp.'/step20g-'.$uuid.'-a.png';
        $disk->put($pathA, (string) file_get_contents($backgroundPath));

        $pathB = null;
        if ($headline !== '') {
            $canvas = $this->loadCanvas($backgroundPath);
            $this->drawHeadline($canvas, $headline, $businessName, $layout, $font, $accentHex);
            $pathB = 'google-posts/'.$stamp.'/step20g-'.$uuid.'-b.png';
            $tmp = tempnam(sys_get_temp_dir(), 'g20') ?: storage_path('app/g20-tmp.png');
            imagepng($canvas, $tmp);
            imagedestroy($canvas);
            $disk->put($pathB, (string) file_get_contents($tmp));
            @unlink($tmp);
        }

        return [
            'path_a' => $pathA,
            'url_a' => $disk->url($pathA),
            'path_b' => $pathB,
            'url_b' => $pathB !== null ? $disk->url($pathB) : null,
            'headline' => $headline,
            'headline_source' => (string) ($options['headline_source'] ?? 'semantic_kernel'),
            'layout' => $layout,
            'business_name' => $businessName,
            'logo_used' => false,
            'accent_hex' => $accentHex,
            'accent_source' => 'AI_STYLE_PALETTE (not persisted as official brand color)',
            'background_provenance' => [
                'path' => $backgroundPath,
                'source' => 'ai_generated_gpt_image_2_high',
            ],
            'overlay_provenance' => [
                'type' => 'deterministic_gd_typography',
                'font' => basename($font),
                'headline' => $headline,
                'business_name' => $businessName,
                'logo' => null,
            ],
            'final_composite_provenance' => 'step20g-graphic-composer-v1',
        ];
    }

    private function fontPath(): string
    {
        $font = (string) config('services.greplio.google_post_graphic_font', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf');
        if (! is_file($font)) {
            $font = '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf';
        }
        if (! is_file($font)) {
            throw new RuntimeException('no_safe_font_available');
        }

        return $font;
    }

    /**
     * @return \GdImage
     */
    private function loadCanvas(string $backgroundPath): mixed
    {
        $image = @imagecreatefrompng($backgroundPath);
        if ($image === false) {
            throw new RuntimeException('background_png_invalid');
        }
        if (imagesx($image) !== 1024 || imagesy($image) !== 1024) {
            $scaled = imagecreatetruecolor(1024, 1024);
            imagecopyresampled($scaled, $image, 0, 0, 0, 0, 1024, 1024, imagesx($image), imagesy($image));
            imagedestroy($image);
            $image = $scaled;
        }

        return $image;
    }

    /**
     * @param  \GdImage  $canvas
     */
    private function drawHeadline(mixed $canvas, string $headline, string $businessName, string $layout, string $font, string $accentHex): void
    {
        $headline = mb_strimwidth($headline, 0, 40, '…');
        $color = imagecolorallocate($canvas, 245, 247, 250);
        $shadow = imagecolorallocatealpha($canvas, 10, 12, 16, 85);
        [$r, $g, $b] = $this->hexToRgb($accentHex);
        $accent = imagecolorallocate($canvas, $r, $g, $b);
        $size = 78;
        $space = $this->textWidth($headline, $font, $size);
        if ($space > 880) {
            $size = (int) floor($size * 880 / $space);
        }

        $x = 512;
        if ($layout === 'RIGHT') {
            $x = 700;
        }
        $y = 830;
        if ($layout === 'RIGHT') {
            $y = 700;
        }
        $this->drawShadowedText($canvas, $headline, $x, $y, $size, $font, $color, $shadow, centered: true);
        imagefilledrectangle($canvas, (int) ($x - 220), (int) ($y + $size + 14), (int) ($x + 220), (int) ($y + $size + 17), $accent);

        if ($businessName !== '') {
            $this->drawShadowedText($canvas, mb_strimwidth($businessName, 0, 32, '…'), $x, (int) ($y + $size + 38), 34, $font, $color, $shadow, centered: true);
        }
    }

    /**
     * @param  \GdImage  $canvas
     */
    private function drawShadowedText(mixed $canvas, string $text, int $centerX, int $y, int $size, string $font, int $color, int $shadow, bool $centered = true): void
    {
        $box = imagettfbbox($size, 0, $font, $text);
        $width = abs($box[2] - $box[0]);
        $x = $centered ? (int) round($centerX - ($width / 2)) : $centerX;
        if ($shadow !== 0) {
            imagettftext($canvas, $size, 0, $x + 3, $y + 3, $shadow, $font, $text);
        }
        imagettftext($canvas, $size, 0, $x, $y, $color, $font, $text);
    }

    private function textWidth(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return abs($box[2] - $box[0]);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            return [201, 162, 39];
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
