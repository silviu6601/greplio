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
        Storage::disk('public')->put($qrPath, $qrPng);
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
            'png_path' => $qrPath,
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
        $html = view('review-growth.material-pdf', [
            'businessName' => $location->name,
            'materialTitle' => self::TYPES[$type],
            'invitation' => self::INVITATION,
            'qrDataUri' => 'data:image/png;base64,'.$base64,
            'scanUrl' => $scanUrl,
        ])->render();

        return (string) Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output();
    }
}
