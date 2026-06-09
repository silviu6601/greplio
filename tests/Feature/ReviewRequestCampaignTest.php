<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestChannel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestCampaignService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;

class ReviewRequestCampaignTest extends FeatureTest
{
    public function test_campaign_uses_default_review_asset_link_snapshot(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.example.test/location',
        ]);
        ReviewRequestAsset::factory()->defaultAsset()->create([
            'location_id' => $location->id,
            'review_link' => 'https://reviews.example.test/default-asset',
        ]);

        $campaign = app(ReviewRequestCampaignService::class)->createCampaign($tenant, $user, [
            'location_id' => $location->id,
            'name' => 'June requests',
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'How was your visit?',
            'message_body' => 'Thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}}.',
        ]);

        $this->assertSame('https://reviews.example.test/default-asset', $campaign->review_url);
        $this->assertSame('asset', $campaign->review_url_source);
    }

    public function test_campaign_rejects_cross_tenant_or_cross_location_assets(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $assetB = ReviewRequestAsset::factory()->create(['location_id' => $locationB->id]);

        $this->expectException(AuthorizationException::class);

        app(ReviewRequestCampaignService::class)->createCampaign($tenantA, $user, [
            'location_id' => $locationA->id,
            'review_request_asset_id' => $assetB->id,
            'name' => 'Unsafe',
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'How was your visit?',
            'message_body' => 'Thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}}.',
        ]);
    }

    public function test_campaign_cannot_be_created_without_review_url(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => null,
        ]);

        $this->expectException(\InvalidArgumentException::class);

        app(ReviewRequestCampaignService::class)->createCampaign($tenant, $user, [
            'location_id' => $location->id,
            'name' => 'No URL',
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'How was your visit?',
            'message_body' => 'Thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}}.',
        ]);
    }

    public function test_campaign_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $campaignA = ReviewRequestCampaign::factory()->create(['location_id' => $locationA->id]);
        $campaignB = ReviewRequestCampaign::factory()->create(['location_id' => $locationB->id]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenantA);

        $ids = ReviewRequestCampaignResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($ids->contains($campaignA->id));
        $this->assertFalse($ids->contains($campaignB->id));
    }
}
