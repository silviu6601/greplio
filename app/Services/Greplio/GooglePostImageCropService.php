<?php

namespace App\Services\Greplio;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Step 20C — non-destructive server-side crop for customer-owned media.
 *
 * The original media row/file is always preserved; the crop creates a new
 * post-ready derivative on the canonical public disk. No layers, text,
 * stickers or generative editing.
 */
class GooglePostImageCropService
{
    /**
     * @return array{path: string, url: string, width: int, height: int}
     */
    public function crop(Media $media, int $x, int $y, int $width, int $height): array
    {
        $sourcePath = $media->getPath();
        if (! is_file($sourcePath)) {
            throw new RuntimeException('Source image is missing.');
        }

        [$originalWidth, $originalHeight] = $this->dimensions($sourcePath, $media->mime_type);
        $x = max(0, $x);
        $y = max(0, $y);
        $width = min(max(1, $width), $originalWidth - $x);
        $height = min(max(1, $height), $originalHeight - $y);

        if ($width < 1 || $height < 1) {
            throw new RuntimeException('Crop region is outside the image.');
        }

        $image = $this->read($sourcePath, $media->mime_type);
        $cropped = imagecreatetruecolor($width, $height);
        if (! $image || ! $cropped) {
            throw new RuntimeException('Image could not be processed.');
        }

        imagecopy($cropped, $image, 0, 0, $x, $y, $width, $height);
        $extension = strtolower($media->extension ?: 'png');
        $safeExtension = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) ? ($extension === 'jpg' ? 'jpeg' : $extension) : 'png';
        $path = 'google-posts/crops/'.date('Y/m/d').'/'.Str::uuid()->toString().'.'.($safeExtension === 'jpeg' ? 'jpg' : $safeExtension);
        $disk = Storage::disk('public');

        $this->write($cropped, $disk, $path, $safeExtension);
        imagedestroy($image);
        imagedestroy($cropped);

        return [
            'path' => $path,
            'url' => $disk->url($path),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensions(string $path, ?string $mime): array
    {
        $size = @getimagesize($path);
        if (! is_array($size)) {
            throw new RuntimeException('Unsupported or malformed image.');
        }

        return [(int) $size[0], (int) $size[1]];
    }

    private function read(string $path, ?string $mime)
    {
        return match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png' => imagecreatefrompng($path),
            'image/webp' => imagecreatefromwebp($path),
            default => @imagecreatefromstring((string) file_get_contents($path)) ?: false,
        };
    }

    /**
     * @param  \GdImage  $image
     */
    private function write($image, $disk, string $path, string $extension): void
    {
        ob_start();
        match ($extension) {
            'png' => imagepng($image),
            'webp' => imagewebp($image),
            default => imagejpeg($image, null, 90),
        };
        $bytes = (string) ob_get_clean();
        $disk->put($path, $bytes);
    }
}
