<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;

class ReviewRequestDuplicateLeadTest extends FeatureTest
{
    public function test_existing_email_lead_can_be_attached_to_same_campaign_without_crashing_or_duplicating(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $existing = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'existing@example.com',
            'phone' => null,
            'phone_normalized' => null,
        ]);

        app(ReviewRequestCampaignService::class)->addRecipient($campaign, [
            'first_name' => 'Existing',
            'email' => 'EXISTING@example.com',
            'phone' => '+15555550100',
            'email_consent' => true,
            'channel_preference' => 'email',
        ]);
        app(ReviewRequestCampaignService::class)->addRecipient($campaign, [
            'email' => 'existing@example.com',
            'email_consent' => true,
            'channel_preference' => 'email',
        ]);

        $this->assertSame(1, ReviewRequestRecipient::query()->where('email', 'existing@example.com')->count());
        $this->assertSame(1, ReviewRequestCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('recipient_id', $existing->id)
            ->count());
        $this->assertTrue(ReviewRequestCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('recipient_id', $existing->id)
            ->firstOrFail()
            ->is_selected);
    }

    public function test_existing_email_lead_can_be_attached_to_different_campaigns(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $firstCampaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $secondCampaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $existing = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'multi@example.com',
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($firstCampaign, $existing);
        app(ReviewRequestCampaignService::class)->addRecipient($secondCampaign, [
            'email' => 'multi@example.com',
            'email_consent' => true,
            'channel_preference' => 'email',
        ]);

        $this->assertSame(1, ReviewRequestRecipient::query()->where('email', 'multi@example.com')->count());
        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $firstCampaign->id,
            'recipient_id' => $existing->id,
        ]);
        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $secondCampaign->id,
            'recipient_id' => $existing->id,
        ]);
    }

    public function test_csv_existing_lead_is_reused_and_duplicate_csv_row_is_skipped(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $existing = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'csv-existing@example.com',
        ]);

        $summary = app(ReviewRequestRecipientImportService::class)->import($tenant, $location, implode("\n", [
            'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
            'Csv,Existing,csv-existing@example.com,,yes,no,email',
            'Csv,Duplicate,csv-existing@example.com,,yes,no,email',
        ]));

        ReviewRequestRecipient::query()
            ->whereIn('id', $summary['recipient_ids'])
            ->get()
            ->each(fn (ReviewRequestRecipient $recipient) => app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient));

        $this->assertSame(1, $summary['imported_rows']);
        $this->assertSame(1, $summary['duplicate_rows']);
        $this->assertSame([$existing->id], $summary['recipient_ids']);
        $this->assertSame(1, ReviewRequestRecipient::query()->where('email', 'csv-existing@example.com')->count());
        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'recipient_id' => $existing->id,
        ]);
    }
}
