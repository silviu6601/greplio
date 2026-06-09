<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers\CampaignRecipientsRelationManager;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class ReviewRequestCsvUploadTest extends FeatureTest
{
    public function test_paste_csv_action_imports_rows_and_selects_them_by_default(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('pasteCsv', null, [
                'csv_content' => implode("\n", [
                    'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
                    'Ana,Example,ana-upload@example.com,,yes,no,email,csv,2026-06-01 10:00:00,Asked at checkout',
                ]),
            ])
            ->assertHasNoTableActionErrors();

        $recipient = ReviewRequestRecipient::query()->where('email', 'ana-upload@example.com')->firstOrFail();

        $this->assertSame('csv', $recipient->consent_source);
        $this->assertNotNull($recipient->consented_at);
        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'is_selected' => true,
        ]);
    }

    public function test_sample_csv_download_content_includes_consent_headers(): void
    {
        $content = app(ReviewRequestSampleCsvService::class)->content();

        $this->assertStringContainsString('consent_source', $content);
        $this->assertStringContainsString('consented_at', $content);
        $this->assertStringContainsString('consent_note', $content);
    }

    public function test_paste_csv_fallback_reports_duplicates_and_invalid_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'email' => 'dupe-csv@example.com',
        ]);

        $summary = app(ReviewRequestRecipientImportService::class)->import($tenant, $location, implode("\n", [
            'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
            'Dupe,Example,dupe-csv@example.com,,yes,no,email,csv,,',
            'Dupe,Again,dupe-csv@example.com,,yes,no,email,csv,,',
            'Bad,Email,not-an-email,,yes,no,email,csv,,',
        ]));

        $this->assertSame(2, $summary['skipped_rows']);
        $this->assertSame(1, $summary['duplicate_rows']);
        $this->assertSame(1, $summary['invalid_rows']);
        $this->assertSame(1, $summary['imported_rows']);
        $this->assertNotEmpty($summary['row_errors']);
    }
}
