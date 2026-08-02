<?php

namespace App\Console\Commands;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ReviewRequestAssetService;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use Illuminate\Console\Command;

class GenerateQrReviewAssetMatrix extends Command
{
    protected $signature = 'greplio:generate-qr-matrix
                            {--output= : Output directory}
                            {--targeted : Only generate the 8 targeted high-risk cases}
                            {--tenant=2 : Tenant ID}';

    protected $description = 'Generate the full QR review asset PDF matrix';

    private const SIZES = ['a6', 'a5', 'a4', 'a3', 'us_letter', 'card_4x6', 'table_tent'];

    private const ORIENTATIONS = ['portrait', 'landscape'];

    private const TEMPLATES = ['premium_centered', 'minimal_clean', 'google_review_text'];

    private const TARGETED_CASES = [
        ['location' => 'Berăria Veche', 'size' => 'a4', 'orientation' => 'portrait', 'template' => 'premium_centered', 'badge' => true, 'url' => true],
        ['location' => 'Berăria Veche', 'size' => 'a4', 'orientation' => 'landscape', 'template' => 'premium_centered', 'badge' => true, 'url' => true],
        ['location' => 'La Umbreluțe', 'size' => 'a6', 'orientation' => 'portrait', 'template' => 'premium_centered', 'badge' => true, 'url' => true],
        ['location' => 'La Umbreluțe', 'size' => 'table_tent', 'orientation' => 'landscape', 'template' => 'google_review_text', 'badge' => true, 'url' => true],
        ['location' => 'Berăria Veche', 'size' => 'a4', 'orientation' => 'portrait', 'template' => 'minimal_clean', 'badge' => false, 'url' => true],
        ['location' => 'Berăria Veche', 'size' => 'a3', 'orientation' => 'landscape', 'template' => 'premium_centered', 'badge' => true, 'url' => true],
        ['location' => 'RoofTop at Exchange Place', 'size' => 'a4', 'orientation' => 'landscape', 'template' => 'premium_centered', 'badge' => true, 'url' => true],
        ['location' => 'Rooftop Bars NYC', 'size' => 'us_letter', 'orientation' => 'portrait', 'template' => 'google_review_text', 'badge' => true, 'url' => true],
    ];

    public function handle(ReviewRequestAssetService $service): int
    {
        $tenant = Tenant::findOrFail((int) $this->option('tenant'));
        $outputDir = $this->option('output') ?? storage_path('app/greplio/exports/qr-review-assets-vertical-fix-'.now()->format('Ymd-His'));
        $pdfDir = $outputDir.'/pdf';
        $targeted = $this->option('targeted');

        if (! is_dir($pdfDir)) {
            mkdir($pdfDir, 0755, true);
        }

        $locations = Location::where('tenant_id', $tenant->id)
            ->whereIn('name', ['Berăria Veche', 'La Umbreluțe', 'Rooftop Bars NYC', 'RoofTop at Exchange Place'])
            ->get()
            ->keyBy('name');

        $count = 0;
        $createdAssets = [];

        if ($targeted) {
            $combinations = self::TARGETED_CASES;
        } else {
            $combinations = $this->allCombinations();
        }
        $total = count($combinations);

        $this->info("Generating {$total} PDFs to {$pdfDir}");
        $bar = $this->output->createProgressBar($total);

        foreach ($combinations as $c) {
            $location = $locations[$c['location']] ?? null;
            if (! $location) {
                $this->warn("Location not found: {$c['location']}");

                continue;
            }

            $asset = $service->createForLocation($tenant, $location, [
                'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
                'status' => ReviewRequestAssetStatus::INACTIVE,
                'review_link' => 'https://search.google.com/local/writereview?placeid=TESTPLACEID',
                'custom_message' => "We'd love your honest feedback.",
                'print_size' => $c['size'],
                'orientation' => $c['orientation'],
                'template_style' => $c['template'],
                'show_google_review_text_badge' => $c['badge'],
                'show_fallback_url' => $c['url'],
                'headline' => 'Leave a Google Review',
            ]);

            $createdAssets[] = $asset;

            $payload = json_decode($asset->qr_payload, true) ?: [];
            $qrDataUri = $payload['svg_data_uri'] ?? (new QRCode)->render($asset->scan_url);

            try {
                $pdf = Pdf::loadView('greplio.review-request-assets.printable', [
                    'asset' => $asset,
                    'qrDataUri' => $qrDataUri,
                ]);

                $locName = str_replace([' ', '/', '\\'], '-', $location->name);
                $badgeLabel = $c['badge'] ? 'badge-on' : 'badge-off';
                $urlLabel = $c['url'] ? 'url-on' : 'url-off';
                $filename = "{$locName}__{$c['size']}__{$c['orientation']}__{$c['template']}__{$badgeLabel}__{$urlLabel}.pdf";

                $pdf->save($pdfDir.'/'.$filename);
                $count++;
            } catch (\Throwable $e) {
                $this->error("Failed: {$c['location']} {$c['size']} {$c['orientation']} {$c['template']}: {$e->getMessage()}");
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        // Clean up created assets
        foreach ($createdAssets as $asset) {
            $asset->delete();
        }

        $this->info("Done. {$count} PDFs generated.");
        $this->info("Output: {$pdfDir}");

        return 0;
    }

    private function allCombinations(): array
    {
        $combos = [];
        $locationNames = ['Berăria Veche', 'La Umbreluțe', 'Rooftop Bars NYC', 'RoofTop at Exchange Place'];
        foreach ($locationNames as $loc) {
            foreach (self::SIZES as $size) {
                foreach (self::ORIENTATIONS as $ori) {
                    foreach (self::TEMPLATES as $tpl) {
                        foreach ([true, false] as $badge) {
                            foreach ([true, false] as $url) {
                                $combos[] = [
                                    'location' => $loc,
                                    'size' => $size,
                                    'orientation' => $ori,
                                    'template' => $tpl,
                                    'badge' => $badge,
                                    'url' => $url,
                                ];
                            }
                        }
                    }
                }
            }
        }

        return $combos;
    }
}
