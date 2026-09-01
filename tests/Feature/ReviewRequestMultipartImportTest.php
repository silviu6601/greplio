<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ImportReviewRequestCampaignLeads;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

class ReviewRequestMultipartImportTest extends FeatureTest
{
    public function test_import_page_renders_normal_multipart_form(): void
    {
        [$tenant, $user, $campaign] = $this->campaignForImport();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ImportReviewRequestCampaignLeads::class, ['record' => $campaign->id])
            ->assertSee('Upload a CSV file or paste CSV content.')
            ->assertSee('name="csv_file"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee(route('dashboard.review-request-campaigns.import-leads', [
                'tenant' => $tenant,
                'campaign' => $campaign,
            ]), false);
    }

    public function test_normal_multipart_csv_import_route_imports_attaches_duplicates_and_redirects_to_builder(): void
    {
        [$tenant, $user, $campaign] = $this->readyEmailCampaignForImport();

        config()->set('services.greplio.review_request_sending.enabled', true);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $response = $this->post($this->importUrl($tenant, $campaign), [
            'csv_file' => UploadedFile::fake()->createWithContent('leads.csv', implode("\n", [
                'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
                'Ana,Example,smocanu1@mailinator.com,+15555550101,yes,yes,both,csv,2026-06-01 10:00:00,Asked at checkout',
                'Mark,Example,smocanu1@mailinator.com,,yes,no,email,csv,2026-06-01 10:00:00,Asked after visit',
                'Sara,Example,,+15555550102,no,yes,sms,csv,2026-06-01 10:00:00,Asked at front desk',
            ])),
            'attestation' => '1',
        ]);

        $response->assertRedirect(ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign->id], panel: 'dashboard', tenant: $tenant));
        $response->assertSessionHas('review_request_import_summary');

        $summary = session('review_request_import_summary');
        $this->assertSame(2, $summary['imported_rows']);
        $this->assertSame(1, $summary['skipped_rows']);
        $this->assertSame(1, $summary['duplicate_rows']);
        $this->assertSame('Duplicate email in this CSV.', $summary['row_errors'][0]['reason']);

        $this->assertSame(1, ReviewRequestRecipient::query()->where('email', 'smocanu1@mailinator.com')->count());
        $this->assertSame(2, ReviewRequestCampaignRecipient::query()->where('campaign_id', $campaign->id)->count());
        $this->assertSame(2, $campaign->refresh()->total_recipients);
        $this->assertSame(1, $campaign->eligible_recipients_count);

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($tenant, $campaign->refresh());
        $this->assertTrue($readiness['is_ready']);
        $this->assertSame(1, $readiness['selected_eligible_leads_count']);
    }

    public function test_paste_fallback_imports_without_file(): void
    {
        [$tenant, $user, $campaign] = $this->campaignForImport();

        $this->actingAs($user);

        $this->post($this->importUrl($tenant, $campaign), [
            'csv_content' => implode("\n", [
                'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
                'Paste,Lead,paste@example.com,,yes,no,email,csv,,',
            ]),
            'attestation' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('review_request_recipients', [
            'tenant_id' => $tenant->id,
            'location_id' => $campaign->location_id,
            'email' => 'paste@example.com',
        ]);
    }

    public function test_empty_upload_and_content_returns_clear_validation_error(): void
    {
        $this->withExceptionHandling();

        [$tenant, $user, $campaign] = $this->campaignForImport();

        $this->actingAs($user);

        $this->from(ReviewRequestCampaignResource::getUrl('import-leads', ['record' => $campaign->id], panel: 'dashboard', tenant: $tenant))
            ->post($this->importUrl($tenant, $campaign))
            ->assertRedirect(ReviewRequestCampaignResource::getUrl('import-leads', ['record' => $campaign->id], panel: 'dashboard', tenant: $tenant))
            ->assertSessionHasErrors(['csv_file']);
    }

    public function test_invalid_file_type_is_rejected(): void
    {
        $this->withExceptionHandling();

        [$tenant, $user, $campaign] = $this->campaignForImport();

        $this->actingAs($user);

        $this->post($this->importUrl($tenant, $campaign), [
            'csv_file' => UploadedFile::fake()->create('leads.pdf', 1, 'application/pdf'),
        ])->assertSessionHasErrors(['csv_file']);
    }

    public function test_existing_tenant_lead_attaches_without_duplicate_campaign_rows(): void
    {
        [$tenant, $user, $campaign] = $this->campaignForImport();
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $campaign->location_id,
            'email' => 'existing-import@example.com',
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);

        $this->post($this->importUrl($tenant, $campaign), [
            'csv_content' => implode("\n", [
                'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
                'Existing,Lead,existing-import@example.com,,yes,no,email',
            ]),
            'attestation' => '1',
        ])->assertRedirect();

        $this->assertSame(1, ReviewRequestRecipient::query()->where('email', 'existing-import@example.com')->count());
        $this->assertSame(1, ReviewRequestCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('recipient_id', $recipient->id)
            ->count());
    }

    public function test_tenant_a_cannot_import_into_tenant_b_campaign(): void
    {
        $this->withExceptionHandling();

        [$tenantA, $userA] = $this->campaignForImport();
        [$tenantB, , $campaignB] = $this->campaignForImport();

        $this->actingAs($userA);

        $this->post($this->importUrl($tenantB, $campaignB), [
            'csv_content' => implode("\n", [
                'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
                'Blocked,Lead,blocked@example.com,,yes,no,email',
            ]),
        ])->assertForbidden();

        $this->assertDatabaseMissing('review_request_recipients', [
            'tenant_id' => $tenantB->id,
            'email' => 'blocked@example.com',
        ]);
        $this->assertNotSame($tenantA->id, $tenantB->id);
    }

    public function test_builder_readiness_is_fresh_after_redirect_and_schedule_is_enabled(): void
    {
        [$tenant, $user, $campaign] = $this->readyEmailCampaignForImport();

        config()->set('services.greplio.review_request_sending.enabled', true);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->post($this->importUrl($tenant, $campaign), [
            'csv_content' => implode("\n", [
                'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference',
                'Ready,Lead,ready-import@example.com,,yes,no,email',
            ]),
            'attestation' => '1',
        ])->assertRedirect();

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertDontSee('Sending is not ready yet')
            ->assertSee('Ready to send to 1 selected leads.')
            ->callAction('schedule', [
                'scheduled_at' => now()->addDay(),
                'scheduled_timezone' => config('app.timezone'),
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $campaign->refresh()->status);
    }

    private function importUrl($tenant, ReviewRequestCampaign $campaign): string
    {
        return route('dashboard.review-request-campaigns.import-leads', [
            'tenant' => $tenant,
            'campaign' => $campaign,
        ]);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: ReviewRequestCampaign}
     */
    private function campaignForImport(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);

        return [$tenant, $user, $campaign];
    }

    /**
     * @return array{0: Tenant, 1: User, 2: ReviewRequestCampaign}
     */
    private function readyEmailCampaignForImport(): array
    {
        [$tenant, $user, $campaign] = $this->campaignForImport();
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::READY,
            'channel' => ReviewRequestChannel::EMAIL,
            'message_body' => 'Hi {{First Name}}, honest feedback: {{Review Link}} Opt out: {{Opt Out Link}}',
            'subject' => 'Feedback for {{Location Name}}',
            'review_url' => 'https://reviews.example.test/import',
        ]);

        return [$tenant, $user, $campaign->refresh()];
    }
}
