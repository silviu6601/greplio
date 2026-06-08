<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestLeadExportService;

class ReviewRequestLeadExportTest extends FeatureTest
{
    public function test_campaign_export_includes_only_campaign_leads_and_expected_fields(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $otherCampaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $campaignLead = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'campaign-export@example.com',
            'email_opted_out_at' => now(),
        ]);
        $otherLead = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'other-campaign-export@example.com',
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $campaignLead);
        app(ReviewRequestCampaignService::class)->attachRecipient($otherCampaign, $otherLead);

        $csv = app(ReviewRequestLeadExportService::class)->forCampaign($campaign);

        $this->assertStringContainsString('first_name,last_name,email,phone,email_consent,sms_consent,consent_source,consented_at,email_opted_out_at,sms_opted_out_at,channel_preference,selected_for_campaign,last_sent_at,status,skip_failure_reason', $csv);
        $this->assertStringContainsString('campaign-export@example.com', $csv);
        $this->assertStringContainsString('email_opted_out_at', $csv);
        $this->assertStringNotContainsString('other-campaign-export@example.com', $csv);
    }

    public function test_tenant_export_excludes_other_tenant_leads(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'tenant-export@example.com',
        ]);
        ReviewRequestRecipient::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLocation->id,
            'email' => 'other-tenant-export@example.com',
        ]);

        $csv = app(ReviewRequestLeadExportService::class)->forTenant($tenant);

        $this->assertStringContainsString('tenant-export@example.com', $csv);
        $this->assertStringNotContainsString('other-tenant-export@example.com', $csv);
    }
}
