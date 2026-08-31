<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers\CampaignRecipientsRelationManager;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class ReviewRequestLeadSelectionTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    public function test_deselected_leads_are_not_sent(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $selected = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'selected@example.com',
            'email_consent' => true,
        ]);
        $excluded = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'excluded@example.com',
            'email_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $selected);
        $excludedCampaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $excluded);
        $excludedCampaignRecipient->update([
            'is_selected' => false,
            'excluded_at' => now(),
            'excluded_reason' => 'Excluded by user.',
        ]);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(0, $campaign->skipped_count);
        $this->assertSame(ReviewRequestRecipientStatus::PENDING, $excludedCampaignRecipient->refresh()->status);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->status);
    }

    public function test_remove_from_campaign_does_not_delete_lead(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'remove-only@example.com',
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('delete', $campaignRecipient)
            ->assertHasNoTableActionErrors();

        $this->assertTrue(ReviewRequestRecipient::query()->whereKey($recipient->id)->exists());
        $this->assertFalse(ReviewRequestCampaignRecipient::query()->whereKey($campaignRecipient->id)->exists());
    }

    public function test_leads_table_shows_clear_consent_eligibility_unsubscribe_and_status_labels(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $eligible = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'eligible-label@example.com',
            'email_consent' => true,
            'consented_at' => now(),
        ]);
        $unsubscribed = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'unsubscribed-label@example.com',
            'email_consent' => true,
            'email_opted_out_at' => now(),
        ]);
        $missingConsent = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'missing-consent-label@example.com',
            'email_consent' => false,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $eligible);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $unsubscribed);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $missingConsent);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->assertSee('Consent recorded')
            ->assertSee('Eligible')
            ->assertSee('Email unsubscribed')
            ->assertSee('Missing consent')
            ->assertSee('Pending');
    }

    public function test_sms_lead_requires_e164_phone_for_eligibility(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->sms()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
        ]);
        $valid = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+40712345678',
            'phone_normalized' => '+40712345678',
            'sms_consent' => true,
        ]);
        $local = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '0712345678',
            'phone_normalized' => '0712345678',
            'sms_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $valid);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $local);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->assertSee('Eligible')
            ->assertSee('Phone must be in E.164 format, for example +40712345678');

        $this->assertSame(1, $campaign->refresh()->eligible_recipients_count);
    }
}
