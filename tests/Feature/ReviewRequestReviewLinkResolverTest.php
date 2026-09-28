<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestChannel;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;

class ReviewRequestReviewLinkResolverTest extends FeatureTest
{
    public function test_place_id_generates_a_direct_write_review_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJDirectReviewPlace',
            'place_id' => 'ChIJDirectReviewPlace',
            'cid' => null,
        ]);

        $resolved = app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location);

        $this->assertSame('https://search.google.com/local/writereview?placeid=ChIJDirectReviewPlace', $resolved['url']);
        $this->assertSame('identity_place_id', $resolved['source']);
        $this->assertSame('Auto-populated from Google Place ID. You can overwrite it.', $resolved['source_label']);
        $this->assertTrue($resolved['is_direct_review_link']);
    }

    public function test_cid_fallback_generates_maps_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'cid',
            'external_id_value' => '743735424535568046',
            'place_id' => null,
            'cid' => '743735424535568046',
        ]);

        $resolved = app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location);

        $this->assertSame('https://maps.google.com/?cid=743735424535568046', $resolved['url']);
        $this->assertSame('identity_cid', $resolved['source']);
        $this->assertSame('Auto-populated from Google CID. Please verify it opens the review form. You can overwrite it.', $resolved['source_label']);
        $this->assertFalse($resolved['is_direct_review_link']);
    }

    public function test_selected_asset_from_another_tenant_or_location_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $asset = ReviewRequestAsset::factory()->create([
            'location_id' => $otherLocation->id,
            'review_link' => 'https://reviews.example.test/other',
        ]);

        $resolved = app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location, $asset);

        $this->assertNull($resolved['url']);
        $this->assertSame('The selected review request asset is not available for this location.', $resolved['error']);
    }

    public function test_official_review_url_is_preferred_for_campaign_snapshot(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=743735424535568046',
        ]);
        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_link' => 'https://g.page/r/CampaignOfficialReview/review',
        ]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJCampaignDirectPlace',
            'place_id' => 'ChIJCampaignDirectPlace',
            'cid' => null,
        ]);

        $campaign = app(ReviewRequestCampaignService::class)->createCampaign($tenant, $user, [
            'location_id' => $location->id,
            'review_request_asset_id' => $asset->id,
            'name' => 'Direct URL campaign',
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'How was your visit?',
            'message_body' => 'Thank you for visiting {{Location Name}}. We would appreciate your honest feedback: {{Review Link}}.',
        ]);

        $this->assertSame('https://g.page/r/CampaignOfficialReview/review', $campaign->review_url);
        $this->assertSame('asset', $campaign->review_url_source);
    }

    public function test_place_id_is_preferred_over_cid_for_a_direct_review_link(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'cid',
            'external_id_value' => '743735424535568046',
            'cid' => '743735424535568046',
        ]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJCampaignDirectPlace',
            'place_id' => 'ChIJCampaignDirectPlace',
            'cid' => null,
        ]);

        $resolved = app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location);

        $this->assertSame('https://search.google.com/local/writereview?placeid=ChIJCampaignDirectPlace', $resolved['url']);
        $this->assertSame('identity_place_id', $resolved['source']);
        $this->assertSame('Auto-populated from Google Place ID. You can overwrite it.', $resolved['source_label']);
        $this->assertTrue($resolved['is_direct_review_link']);
    }

    public function test_existing_campaign_snapshot_is_not_changed_automatically(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_url' => 'https://maps.google.com/?cid=743735424535568046',
            'review_url_source' => 'location_cid',
        ]);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJLaterPlaceId',
            'place_id' => 'ChIJLaterPlaceId',
        ]);

        $this->assertSame('https://maps.google.com/?cid=743735424535568046', $campaign->refresh()->review_url);
        $this->assertSame('location_cid', $campaign->review_url_source);
    }
}
