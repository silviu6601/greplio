<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

class ReviewRequestAssetScanEventTest extends FeatureTest
{
    public function test_scan_event_migration_creates_expected_table(): void
    {
        $this->assertTrue(Schema::hasTable('review_request_asset_scan_events'));
        $this->assertTrue(Schema::hasColumns('review_request_asset_scan_events', [
            'tenant_id',
            'location_id',
            'review_request_asset_id',
            'scanned_at',
            'source',
            'metadata',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_scan_event_model_relations_work(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $event = ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $asset->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $this->assertTrue($event->tenant->is($tenant));
        $this->assertTrue($event->location->is($location));
        $this->assertTrue($event->reviewRequestAsset->is($asset));
    }

    public function test_backfill_creates_one_legacy_single_scan_event(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $scannedAt = CarbonImmutable::parse('2026-08-02 16:18:35');
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'scan_count' => 1,
            'last_scanned_at' => $scannedAt,
        ]);

        $this->artisan('greplio:backfill-qr-scan-events')->assertSuccessful();

        $events = ReviewRequestAssetScanEvent::query()
            ->where('review_request_asset_id', $asset->id)
            ->get();

        $this->assertCount(1, $events);
        $this->assertSame($tenant->id, $events->first()->tenant_id);
        $this->assertSame($location->id, $events->first()->location_id);
        $this->assertSame(ReviewRequestAssetScanEvent::SOURCE_LEGACY_SINGLE_SCAN, $events->first()->source);
        $this->assertTrue($events->first()->scanned_at->equalTo($scannedAt));
    }

    public function test_backfill_is_idempotent(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $this->artisan('greplio:backfill-qr-scan-events')->assertSuccessful();
        $this->artisan('greplio:backfill-qr-scan-events')->assertSuccessful();

        $this->assertSame(1, ReviewRequestAssetScanEvent::query()
            ->where('review_request_asset_id', $asset->id)
            ->where('source', ReviewRequestAssetScanEvent::SOURCE_LEGACY_SINGLE_SCAN)
            ->count());
    }

    public function test_backfill_does_not_fabricate_multi_scan_history(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'scan_count' => 7,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $this->artisan('greplio:backfill-qr-scan-events')->assertSuccessful();

        $this->assertSame(0, ReviewRequestAssetScanEvent::query()
            ->where('review_request_asset_id', $asset->id)
            ->count());
    }

    public function test_backfill_ignores_zero_scan_assets(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'scan_count' => 0,
            'last_scanned_at' => null,
        ]);

        $this->artisan('greplio:backfill-qr-scan-events')->assertSuccessful();

        $this->assertSame(0, ReviewRequestAssetScanEvent::query()
            ->where('review_request_asset_id', $asset->id)
            ->count());
    }
}
