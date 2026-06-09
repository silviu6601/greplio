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

        $this->assertSame($reviewLink, $payload['review_link']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $payload['svg_data_uri']);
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
