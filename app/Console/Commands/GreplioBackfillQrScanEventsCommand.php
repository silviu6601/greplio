<?php

namespace App\Console\Commands;

use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Collection;

#[Signature('greplio:backfill-qr-scan-events')]
#[Description('Backfill known single QR scan events from review request assets.')]
class GreplioBackfillQrScanEventsCommand extends Command implements Isolatable
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $created = 0;
        $existing = 0;

        ReviewRequestAsset::query()
            ->where('scan_count', 1)
            ->whereNotNull('last_scanned_at')
            ->orderBy('id')
            ->chunkById(500, function (Collection $assets) use (&$created, &$existing): void {
                foreach ($assets as $asset) {
                    $event = ReviewRequestAssetScanEvent::query()->firstOrCreate([
                        'review_request_asset_id' => $asset->id,
                        'source' => ReviewRequestAssetScanEvent::SOURCE_LEGACY_SINGLE_SCAN,
                        'scanned_at' => $asset->last_scanned_at,
                    ], [
                        'tenant_id' => $asset->tenant_id,
                        'location_id' => $asset->location_id,
                        'metadata' => [],
                    ]);

                    if ($event->wasRecentlyCreated) {
                        $created++;
                    } else {
                        $existing++;
                    }
                }
            });

        $zeroScanAssets = ReviewRequestAsset::query()->where('scan_count', 0)->count();
        $multiScanAssets = ReviewRequestAsset::query()->where('scan_count', '>', 1)->count();

        $this->info(sprintf(
            'Backfilled %d QR scan events, skipped %d existing events, ignored %d zero-scan assets, and did not fabricate history for %d multi-scan assets.',
            $created,
            $existing,
            $zeroScanAssets,
            $multiScanAssets,
        ));

        return self::SUCCESS;
    }
}
