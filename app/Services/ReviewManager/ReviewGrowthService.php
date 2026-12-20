<?php

namespace App\Services\ReviewManager;

use App\Models\Location;
use App\Models\ReviewGrowthMaterial;
use App\Models\ReviewGrowthReminder;
use App\Models\ReviewMaterialScan;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;

/**
 * Ethical review collection: official destination, neutral invitation copy,
 * printable materials and scan measurement that is always separate from the
 * Google review count.
 */
class ReviewGrowthService
{
    public const TYPES = [
        'business_card' => 'Business card',
        'table_tent' => 'Table tent',
        'poster' => 'Poster',
        'receipt_insert' => 'Receipt insert',
    ];

    public const INVITATION = 'Tell us about your experience.';

    /**
     * Print geometry per material. All values are physical print sizes, not
     * the same A4 portrait sheet reused for every type.
     *
     * @return array<string, array<string, mixed>>
     */
    public const PRINT_SPECS = [
        'business_card' => ['width_mm' => 89, 'height_mm' => 51, 'orientation' => 'landscape', 'paper' => [0, 0, 252, 145]],
        'table_tent' => ['width_mm' => 102, 'height_mm' => 152, 'orientation' => 'portrait', 'paper' => [0, 0, 289, 431]],
        'poster' => ['width_mm' => 210, 'height_mm' => 297, 'orientation' => 'portrait', 'paper' => [0, 0, 595, 842]],
        'receipt_insert' => ['width_mm' => 80, 'height_mm' => 100, 'orientation' => 'portrait', 'paper' => [0, 0, 227, 283]],
    ];

    public function materials(Location $location): mixed
    {
        return $location->reviewGrowthMaterials()->latest('created_at')->limit(50)->get();
    }

    public function reminders(Location $location): mixed
    {
        return $location->reviewGrowthReminders()->latest('created_at')->limit(25)->get();
    }

    public function reviewDestination(Location $location): ?string
    {
        $placeId = $this->placeId($location);

        if ($placeId === null || $placeId === '') {
            return null;
        }

        return 'https://search.google.com/local/writereview?placeid='.rawurlencode($placeId);
    }

    public function generateMaterial(Location $location, User $user, string $type): ReviewGrowthMaterial
    {
        if (! array_key_exists($type, self::TYPES)) {
            throw new \InvalidArgumentException('Unsupported review material type.');
        }

        $reviewUrl = $this->reviewDestination($location);

        if ($reviewUrl === null) {
            throw new \LogicException('This location has no verified Google review destination yet.');
        }

        $uuid = (string) Str::uuid();
        $scanUrl = url('/r/'.$uuid);
        $directory = 'review-materials/'.$location->tenant_id.'/'.$location->getKey().'/'.$uuid;
        $qrPng = $this->qrPng($scanUrl);
        $qrPath = $directory.'/qr.png';
        $pdfPath = $directory.'/material.pdf';
        $pngPath = $directory.'/material.png';
        Storage::disk('public')->put($qrPath, $qrPng);
        Storage::disk('public')->put($pngPath, $this->designedPng($location, $type, $qrPng));
        Storage::disk('public')->put($pdfPath, $this->pdf($location, $type, $qrPng, $scanUrl));

        return $location->reviewGrowthMaterials()->create([
            'uuid' => $uuid,
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'material_type' => $type,
            'title' => self::TYPES[$type],
            'review_url' => $reviewUrl,
            'scan_url' => $scanUrl,
            'qr_path' => $qrPath,
            'png_path' => $pngPath,
            'pdf_path' => $pdfPath,
            'created_by' => $user->getKey(),
        ]);
    }

    public function recordScan(ReviewGrowthMaterial $material, Request $request): void
    {
        $visitorKey = hash('sha256', $request->ip().'|'.($request->userAgent() ?? ''));
        $recent = $material->scans()
            ->where('visitor_key', $visitorKey)
            ->where('scanned_at', '>=', now()->subMinutes(5))
            ->exists();

        if ($recent) {
            return;
        }

        ReviewMaterialScan::query()->create([
            'material_id' => $material->getKey(),
            'tenant_id' => $material->tenant_id,
            'location_id' => $material->location_id,
            'visitor_key' => $visitorKey,
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'scanned_at' => now(),
        ]);
    }

    public function createReminder(Location $location, User $user, ?int $materialId, string $title): ReviewGrowthReminder
    {
        return $location->reviewGrowthReminders()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'material_id' => $materialId,
            'title' => trim($title) !== '' ? trim($title) : 'Ask the next customer for a review',
            'status' => 'pending',
            'due_at' => now()->addDay(),
            'created_by' => $user->getKey(),
        ]);
    }

    public function snoozeReminder(ReviewGrowthReminder $reminder): ReviewGrowthReminder
    {
        $reminder->forceFill([
            'status' => 'snoozed',
            'snooze_until' => now()->addHours(24),
        ])->save();

        return $reminder;
    }

    public function completeReminder(ReviewGrowthReminder $reminder): ReviewGrowthReminder
    {
        $reminder->forceFill([
            'status' => 'completed',
            'snooze_until' => null,
            'completed_at' => now(),
        ])->save();

        return $reminder;
    }

    private function placeId(Location $location): ?string
    {
        $snapshot = $location->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')
            ->latest('id')
            ->first();
        $placeId = data_get($snapshot?->normalized, 'place_id')
            ?? data_get($snapshot?->normalized, 'google_place_id');

        if (filled($placeId)) {
            return (string) $placeId;
        }

        // Bundle's Google location id is not a place id; never guess it.
        return null;
    }

    private function qrPng(string $content): string
    {
        $options = new QROptions([
            'outputType' => 'png',
            'outputBase64' => false,
            'scale' => 10,
            'margin' => 4,
        ]);

        return (string) (new QRCode($options))->render($content);
    }

    private function pdf(Location $location, string $type, string $qrPng, string $scanUrl): string
    {
        $base64 = base64_encode($qrPng);
        $spec = self::PRINT_SPECS[$type];
        $html = view('review-growth.material-pdf', [
            'businessName' => $location->name,
            'materialTitle' => self::TYPES[$type],
            'invitation' => self::INVITATION,
            'qrDataUri' => 'data:image/png;base64,'.$base64,
            'scanUrl' => $scanUrl,
            'materialType' => $type,
            'widthMm' => $spec['width_mm'],
            'heightMm' => $spec['height_mm'],
            'orientation' => $spec['orientation'],
        ])->render();

        return (string) Pdf::loadHTML($html)
            ->setPaper($spec['paper'], $spec['orientation'])
            ->output();
    }

    private function designedPng(Location $location, string $type, string $qrPng): string
    {
        $spec = self::PRINT_SPECS[$type];
        $scale = 16;
        $width = (int) round($spec['width_mm'] * $scale * 0.75);
        $height = (int) round($spec['height_mm'] * $scale * 0.75);
        $manager = new ImageManager(new GdDriver);
        $canvas = $manager->create($width, $height)->fill('#ffffff');
        $black = '#111827';
        $grey = '#6b7280';
        $qr = $manager->read($qrPng);
        $qrSize = (int) round(min($width, $height) * 0.42);
        $qr = $qr->resize($qrSize, $qrSize);
        $qrX = (int) round(($width - $qrSize) / 2);
        $qrY = (int) round($height * 0.36);
        $canvas->place($qr, 'top-left', $qrX, $qrY);
        $font = $this->fontPath(true);
        $fontRegular = $this->fontPath(false);
        $nameSize = (int) max(14, round($height * 0.055));
        $inviteSize = (int) max(12, round($height * 0.04));
        $metaSize = (int) max(10, round($height * 0.025));
        $nameMaxWidth = (int) round($width * 0.84);
        $nameLines = $this->fitLines($location->name, $font, $nameSize, $nameMaxWidth, $height, 0.20);
        $nameSize = (int) ($nameLines['size'] ?? $nameSize);
        $nameLines = $nameLines['lines'];
        $lineHeight = (int) round($nameSize * 1.25);
        $inviteLines = $this->wrapToWidth(self::INVITATION, $fontRegular, $inviteSize, (int) round($width * 0.8));
        $nameY = (int) round($height * 0.08);

        foreach ($nameLines as $line) {
            $canvas->text($line, $width / 2, $nameY, function ($text) use ($font, $nameSize, $black): void {
                $text->filename($font)->size($nameSize)->color($black)->align('center')->valign('top');
            });
            $nameY += $lineHeight;
        }

        $inviteY = (int) max($nameY + round($height * 0.03), round($height * 0.17));

        foreach ($inviteLines as $line) {
            $canvas->text($line, $width / 2, $inviteY, function ($text) use ($fontRegular, $inviteSize, $grey): void {
                $text->filename($fontRegular)->size($inviteSize)->color($grey)->align('center')->valign('top');
            });
            $inviteY += (int) round($inviteSize * 1.35);
        }

        $metaY = (int) round($height * 0.9);
        $canvas->text(self::TYPES[$type], $width / 2, $metaY, function ($text) use ($fontRegular, $metaSize, $grey): void {
            $text->filename($fontRegular)->size($metaSize)->color($grey)->align('center')->valign('bottom');
        });

        return (string) $canvas->toPng();
    }

    private function fontPath(bool $bold): string
    {
        $base = base_path('vendor/dompdf/dompdf/lib/fonts/');
        $file = $bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';

        return $base.$file;
    }

    private function truncate(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length - 1).'…' : $value;
    }

    /**
     * @return array<int, string>
     */
    /**
     * Word-wrap text to an actual pixel width and shrink the font size when the
     * business name would otherwise overflow its printable area.
     *
     * @return array{lines: array<int, string>, size: int}
     */
    private function fitLines(string $text, string $font, int $size, int $maxWidth, int $canvasHeight, float $maxHeightShare): array
    {
        $text = trim($text);

        if ($text === '') {
            return ['lines' => [''], 'size' => $size];
        }

        for ($candidate = $size; $candidate >= 13; $candidate--) {
            $lines = $this->wrapToWidth($text, $font, $candidate, $maxWidth);
            $lineHeight = (int) round($candidate * 1.25);

            if (count($lines) * $lineHeight <= $canvasHeight * $maxHeightShare) {
                return ['lines' => $lines, 'size' => $candidate];
            }
        }

        return ['lines' => $this->wrapToWidth($text, $font, 13, $maxWidth), 'size' => 13];
    }

    /**
     * @return array<int, string>
     */
    private function wrapToWidth(string $text, string $font, int $size, int $maxWidth): array
    {
        $words = preg_split('/\s+/', trim($text)) ?: [$text];
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            if ($this->textWidth($word, $font, $size) > $maxWidth) {
                $chunks = $this->breakLongWord($word, $font, $size, $maxWidth);

                foreach ($chunks as $chunk) {
                    if ($this->textWidth($current === '' ? $chunk : $current.' '.$chunk, $font, $size) <= $maxWidth) {
                        $current = $current === '' ? $chunk : $current.' '.$chunk;

                        continue;
                    }

                    if ($current !== '') {
                        $lines[] = $current;
                    }

                    $current = $chunk;
                }

                continue;
            }

            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($this->textWidth($candidate, $font, $size) <= $maxWidth || $current === '') {
                $current = $candidate;

                continue;
            }

            $lines[] = $current;
            $current = $word;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? [$text] : $lines;
    }

    /**
     * @return array<int, string>
     */
    private function breakLongWord(string $word, string $font, int $size, int $maxWidth): array
    {
        $chunks = [];
        $current = '';
        $characters = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($characters as $character) {
            $candidate = $current.$character;

            if ($this->textWidth($candidate, $font, $size) > $maxWidth && $current !== '') {
                $chunks[] = $current;
                $current = $character;

                continue;
            }

            $current = $candidate;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks === [] ? [$word] : $chunks;
    }

    private function textWidth(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        if ($box === false) {
            return (int) round(mb_strlen($text) * $size * 0.6);
        }

        return (int) abs($box[2] - $box[0]);
    }
}
