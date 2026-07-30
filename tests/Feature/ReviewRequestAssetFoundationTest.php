<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Services\Greplio\ReviewRequestAssetService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class ReviewRequestAssetFoundationTest extends FeatureTest
{
    public function test_tenant_can_create_asset_for_own_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/location-a',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertTrue($asset->tenant->is($tenant));
        $this->assertTrue($asset->location->is($location));
        $this->assertSame(ReviewRequestAssetType::FRONT_DESK_SIGN, $asset->asset_type);
        $this->assertSame(ReviewRequestAssetStatus::ACTIVE, $asset->status);
        $this->assertTrue($asset->is_default);
        $this->assertNotEmpty($asset->qr_payload);
        $this->assertNotNull($asset->public_key);
        $this->assertSame(0, $asset->scan_count);
        $this->assertNull($asset->last_scanned_at);
        $this->assertStringContainsString('/r/', $asset->scan_url);
    }

    public function test_tenant_cannot_create_asset_for_another_tenants_location(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->expectException(AuthorizationException::class);

        app(ReviewRequestAssetService::class)->createForLocation($tenantA, $locationB, [
            'asset_type' => ReviewRequestAssetType::TABLE_TENT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/location-b',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
    }

    public function test_unsafe_wording_is_sanitized(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::RECEIPT_INSERT,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/safe',
            'custom_message' => 'Leave us a 5-star review for a discount.',
        ]);

        $this->assertSame(ReviewRequestAsset::SAFE_DEFAULT_MESSAGE, $asset->custom_message);
        $this->assertStringNotContainsStringIgnoringCase('5-star', $asset->custom_message);
        $this->assertStringNotContainsStringIgnoringCase('discount', $asset->custom_message);
        $this->assertTrue($asset->metadata['safe_wording_applied']);
    }

    public function test_qr_payload_contains_review_link(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $reviewLink = 'https://reviews.example.com/location-a?source=front-desk';

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => $reviewLink,
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
        $payload = json_decode($asset->qr_payload, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('tracked_redirect', $payload['target_type']);
        $this->assertNotNull($payload['scan_url']);
        $this->assertStringContainsString('/r/', $payload['scan_url']);
        $this->assertSame($reviewLink, $payload['review_link']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $payload['svg_data_uri']);
        $this->assertNotNull($payload['generated_at']);
    }

    public function test_public_key_is_generated_on_create(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertNotNull($asset->public_key);
        $this->assertTrue(Str::isUuid($asset->public_key));

        $duplicate = ReviewRequestAsset::query()
            ->where('public_key', $asset->public_key)
            ->whereKeyNot($asset->id)
            ->exists();

        $this->assertFalse($duplicate, 'Public key must be unique.');
    }

    public function test_invalid_review_link_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'javascript:alert(1)',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame('', $asset->review_link);
        $this->assertFalse($asset->isScannable());
    }

    public function test_scan_increments_count_and_sets_last_scanned_at(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame(0, $asset->scan_count);
        $this->assertNull($asset->last_scanned_at);
        $this->assertTrue($asset->isScannable());

        $asset->recordScan();
        $asset->refresh();

        $this->assertSame(1, $asset->scan_count);
        $this->assertNotNull($asset->last_scanned_at);
    }

    public function test_scan_route_redirects_active_asset(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $response = $this->get('/r/'.$asset->public_key);

        $response->assertRedirect('https://reviews.example.com/test');
        $response->assertStatus(302);

        $asset->refresh();
        $this->assertSame(1, $asset->scan_count);
        $this->assertNotNull($asset->last_scanned_at);
    }

    public function test_scan_route_does_not_redirect_inactive_asset(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $asset = app(ReviewRequestAssetService::class)->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::INACTIVE,
            'review_link' => 'https://reviews.example.com/test',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $response = $this->get('/r/'.$asset->public_key);

        $response->assertRedirect('https://www.google.com/search');

        $asset->refresh();
        $this->assertSame(0, $asset->scan_count);
    }

    public function test_scan_route_handles_missing_asset_gracefully(): void
    {
        $response = $this->get('/r/'.fake()->uuid());

        $response->assertRedirect('https://www.google.com/search');
    }

    public function test_duplicate_active_default_asset_is_handled_safely(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $service = app(ReviewRequestAssetService::class);

        $firstAsset = $service->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/first',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);
        $secondAsset = $service->createForLocation($tenant, $location, [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
            'review_link' => 'https://reviews.example.com/second',
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
        ]);

        $this->assertSame(ReviewRequestAssetStatus::INACTIVE, $firstAsset->refresh()->status);
        $this->assertFalse($firstAsset->is_default);
        $this->assertTrue($secondAsset->refresh()->is_default);
        $this->assertSame(1, ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('asset_type', ReviewRequestAssetType::FRONT_DESK_SIGN)
            ->where('status', ReviewRequestAssetStatus::ACTIVE)
            ->where('is_default', true)
            ->count());
    }

    public function test_review_request_asset_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $tenantAAsset = ReviewRequestAsset::factory()->create([
            'location_id' => $locationA->id,
        ]);
        $tenantBAsset = ReviewRequestAsset::factory()->create([
            'location_id' => $locationB->id,
        ]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $assetIds = ReviewRequestAssetResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($assetIds->contains($tenantAAsset->id));
        $this->assertFalse($assetIds->contains($tenantBAsset->id));
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
