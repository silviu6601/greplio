<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Support\AdvancedMonitoringRecordDetails;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use ReflectionClass;

class AdvancedMonitoringHistoryTablesTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_review_import_history_default_table_is_customer_friendly(): void
    {
        $source = $this->source(ReviewSyncRunResource::class);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('reviews_found'\\).*TextColumn::make\\('new_reviews_count'\\).*TextColumn::make\\('updated_reviews_count'\\).*TextColumn::make\\('finished_at'\\).*recordActions/s", $source);
        $this->assertStringContainsString("->label(__('Reviews Found'))", $source);
        $this->assertStringNotContainsString("TextColumn::make('provider_slug')", $source);
        $this->assertStringNotContainsString("SelectFilter::make('provider_slug')", $source);
        $this->assertStringNotContainsString("TextColumn::make('requested_depth')", $source);
        $this->assertStringNotContainsString("TextColumn::make('started_at')", $source);
        $this->assertStringNotContainsString("->label(__('Provider'))", $source);
        $this->assertStringContainsString('ActionGroup::make([', $source);
        $this->assertStringContainsString("Action::make('viewDetails')", $source);
        $this->assertStringContainsString("->label(__('View details'))", $source);
        $this->assertStringContainsString('DeleteAction::make()', $source);
        $this->assertStringNotContainsString("Action::make('retryFailed')", $source);
        $this->assertSame('Completed', ReviewSyncRunResource::statusLabel(ReviewSyncStatus::COMPLETED));
        $this->assertSame('Waiting', ReviewSyncRunResource::statusLabel(ReviewSyncStatus::PENDING));
        $this->assertSame('Running', ReviewSyncRunResource::statusLabel(ReviewSyncStatus::RUNNING));
        $this->assertSame('Failed', ReviewSyncRunResource::statusLabel(ReviewSyncStatus::FAILED));
    }

    public function test_google_profile_data_updates_default_table_summarizes_profile_data(): void
    {
        $source = $this->source(BusinessProfileSyncRunResource::class);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('profile_summary'\\).*TextColumn::make\\('finished_at'\\).*recordActions/s", $source);
        $this->assertStringContainsString("->label(__('Google Profile Data'))", $source);
        $this->assertStringContainsString('ActionGroup::make([', $source);
        $this->assertStringContainsString("Action::make('viewDetails')", $source);
        $this->assertStringContainsString("->label(__('View details'))", $source);
        $this->assertStringContainsString('DeleteAction::make()', $source);
        $this->assertStringNotContainsString("Action::make('retryFailed')", $source);
        $this->assertStringNotContainsString("TextColumn::make('provider_slug')", $source);
        $this->assertStringNotContainsString("TextColumn::make('raw_task_id')", $source);
        $this->assertStringNotContainsString("TextColumn::make('raw_payload')", $source);
        $this->assertStringNotContainsString('dataforseo', strtolower($source));

        $location = Location::factory()->create(['name' => 'Profile Duplicate Name']);
        $snapshot = BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => 'Profile Duplicate Name',
            'rating' => 4.5,
            'review_count' => 1175,
            'total_photos' => 32,
            'website' => 'https://example.test',
            'domain' => 'example.test',
            'phone' => '+15555550123',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()
            ->forSnapshot($snapshot)
            ->create(['status' => ReviewSyncStatus::COMPLETED]);

        $summary = BusinessProfileSyncRunResource::profileDataSummary($syncRun->refresh()->load('businessProfileSnapshot'));

        $this->assertNotSame($location->name, $summary);
        $this->assertStringContainsString('4.5 rating', $summary);
        $this->assertStringContainsString('1,175 reviews', $summary);
        $this->assertStringContainsString('% complete', $summary);
        $this->assertStringContainsString('32 photos', $summary);
        $this->assertStringContainsString('Website present', $summary);
        $this->assertStringContainsString('Phone present', $summary);
    }

    public function test_history_pages_render_without_provider_debug_wording_and_keep_tenant_scope(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible Location']);
        $foreignLocation = Location::factory()->create(['name' => 'Hidden Location']);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'reviews_found' => 12,
            'new_reviews_count' => 2,
            'updated_reviews_count' => 1,
            'finished_at' => now(),
        ]);
        ReviewSyncRun::factory()->create([
            'location_id' => $foreignLocation->id,
            'provider_slug' => 'dataforseo',
        ]);

        $snapshot = BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => 1175,
        ]);
        BusinessProfileSyncRun::factory()->forSnapshot($snapshot)->create([
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'secret-task-id',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Location')
            ->assertSee('Status')
            ->assertSee('Reviews Found')
            ->assertSee('New')
            ->assertSee('Updated')
            ->assertSee('Finished At')
            ->assertSee('Visible Location')
            ->assertDontSee('Hidden Location')
            ->assertDontSee('dataforseo')
            ->assertDontSee('Provider')
            ->assertDontSee('Depth')
            ->assertDontSee('Started At');

        $this->get(BusinessProfileSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Location')
            ->assertSee('Status')
            ->assertSee('Google Profile Data')
            ->assertSee('Finished At')
            ->assertSee('Visible Location')
            ->assertSee('4.5 rating')
            ->assertSee('1,175 reviews')
            ->assertDontSee('Hidden Location')
            ->assertDontSee('dataforseo')
            ->assertDontSee('Provider')
            ->assertDontSee('secret-task-id')
            ->assertDontSee('raw_payload');
    }

    public function test_review_import_history_details_render_summary_json_and_redact_sensitive_values(): void
    {
        $location = Location::factory()->create(['name' => 'Details Location']);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'reviews_found' => 9,
            'new_reviews_count' => 3,
            'updated_reviews_count' => 2,
            'raw_task_id' => 'secret-task-id',
            'metadata' => [
                'api_token' => 'secret-token',
                'authorization' => 'Bearer secret',
                'safe_count' => 9,
            ],
            'started_at' => now()->subMinutes(5),
            'finished_at' => now(),
        ]);

        $html = view('filament.dashboard.advanced-monitoring.details', [
            'sections' => AdvancedMonitoringRecordDetails::reviewSyncRunSections($syncRun),
        ])->render();

        $this->assertStringContainsString('Summary', $html);
        $this->assertStringContainsString('Parent record JSON', $html);
        $this->assertStringContainsString('Related data JSON', $html);
        $this->assertStringContainsString('Details Location', $html);
        $this->assertStringContainsString('Reviews Found', $html);
        $this->assertStringContainsString('new_reviews_count', $html);
        $this->assertStringContainsString('safe_count', $html);
        $this->assertStringContainsString('[redacted]', $html);
        $this->assertStringNotContainsString('secret-task-id', $html);
        $this->assertStringNotContainsString('secret-token', $html);
        $this->assertStringNotContainsString('Bearer secret', $html);
    }

    public function test_google_profile_details_render_parent_and_snapshot_json_with_redaction(): void
    {
        $location = Location::factory()->create(['name' => 'Profile Details Location']);
        $snapshot = BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => 4.7,
            'review_count' => 1188,
            'total_photos' => 44,
            'phone' => '+15555550123',
            'raw_payload' => [
                'webhook_signature' => 'secret-signature',
                'public_value' => 'visible',
            ],
        ]);
        $syncRun = BusinessProfileSyncRun::factory()
            ->forSnapshot($snapshot)
            ->create([
                'status' => ReviewSyncStatus::COMPLETED,
                'raw_task_id' => 'profile-task-secret',
                'metadata' => [
                    'credential' => 'private-credential',
                ],
            ]);

        $html = view('filament.dashboard.advanced-monitoring.details', [
            'sections' => AdvancedMonitoringRecordDetails::businessProfileSyncRunSections($syncRun->refresh()),
        ])->render();

        $this->assertStringContainsString('Summary', $html);
        $this->assertStringContainsString('Parent record JSON', $html);
        $this->assertStringContainsString('Related profile data JSON', $html);
        $this->assertStringContainsString('Profile Details Location', $html);
        $this->assertStringContainsString('4.7', $html);
        $this->assertStringContainsString('1,188', $html);
        $this->assertStringContainsString('44', $html);
        $this->assertStringContainsString('public_value', $html);
        $this->assertStringContainsString('visible', $html);
        $this->assertStringContainsString('[redacted]', $html);
        $this->assertStringNotContainsString('profile-task-secret', $html);
        $this->assertStringNotContainsString('private-credential', $html);
        $this->assertStringNotContainsString('secret-signature', $html);
        $this->assertStringNotContainsString('+15555550123', $html);
    }

    public function test_google_profile_details_show_clear_message_without_snapshot(): void
    {
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'business_profile_snapshot_id' => null,
            'status' => ReviewSyncStatus::COMPLETED,
        ]);

        $html = view('filament.dashboard.advanced-monitoring.details', [
            'sections' => AdvancedMonitoringRecordDetails::businessProfileSyncRunSections($syncRun),
        ])->render();

        $this->assertStringContainsString('No related profile snapshot found for this run.', $html);
    }

    /**
     * @param  class-string  $class
     */
    private function source(string $class): string
    {
        return file_get_contents((new ReflectionClass($class))->getFileName());
    }
}
