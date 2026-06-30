<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Support\AdvancedMonitoringRecordDetails;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\ProviderRawPayload;
use App\Models\Review;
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
        $this->assertStringContainsString("Action::make('viewJson')", $source);
        $this->assertStringContainsString("->label(__('View JSON'))", $source);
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
        $this->assertStringContainsString("Action::make('viewJson')", $source);
        $this->assertStringContainsString("->label(__('View JSON'))", $source);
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

    public function test_google_live_checks_default_table_is_customer_friendly(): void
    {
        $source = $this->source(GoogleLiveCheckResource::class);

        $this->assertMatchesRegularExpression("/TextColumn::make\\('location\\.name'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('result_summary'\\).*TextColumn::make\\('last_checked_at'\\).*recordActions/s", $source);
        $this->assertSame('Google Live Checks', GoogleLiveCheckResource::getNavigationLabel());
        $this->assertStringContainsString("->label(__('Result Summary'))", $source);
        $this->assertStringContainsString("Action::make('viewJson')", $source);
        $this->assertStringContainsString("->label(__('View JSON'))", $source);
        $this->assertStringNotContainsString("TextColumn::make('provider')", $source);
        $this->assertStringNotContainsString("TextColumn::make('task_id')", $source);
        $this->assertStringNotContainsString('dataforseo', strtolower($source));

        $this->assertSame('Completed', GoogleLiveCheckResource::statusLabel('completed'));
        $this->assertSame('Waiting', GoogleLiveCheckResource::statusLabel('pending'));
        $this->assertSame('Running', GoogleLiveCheckResource::statusLabel('processing'));
        $this->assertSame('Failed', GoogleLiveCheckResource::statusLabel('failed'));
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

        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'completed',
            'last_checked_at' => now(),
            'metadata' => ['result_count' => 1],
        ]);
        LocationSeoProviderTask::factory()->create([
            'location_id' => $foreignLocation->id,
        ]);

        $this->get(GoogleLiveCheckResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Location')
            ->assertSee('Status')
            ->assertSee('Result Summary')
            ->assertSee('Finished At')
            ->assertSee('Visible Location')
            ->assertSee('Google data found')
            ->assertDontSee('Hidden Location')
            ->assertDontSee('dataforseo')
            ->assertDontSee('Provider')
            ->assertDontSee('task-');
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

    public function test_advanced_monitoring_json_route_returns_pretty_redacted_review_json(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'JSON Review Location']);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'review-json-task',
            'reviews_found' => 10,
            'new_reviews_count' => 2,
            'metadata' => [
                'api_key' => 'secret-key',
                'authorization' => 'Bearer secret',
                'safe_value' => 'visible',
                'long_value' => str_repeat('a', 2100),
            ],
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'reviews_task_get_response',
            'source_type' => 'ReviewSyncRun',
            'source_id' => $syncRun->id,
            'external_task_id' => 'review-json-task',
            'payload_json' => [
                'tasks' => [[
                    'data' => ['sort_by' => 'newest'],
                    'result' => [[
                        'items' => [
                            ['review_id' => 'review-from-response', 'review_text' => 'Stored response review'],
                        ],
                    ]],
                ]],
            ],
        ]);
        $itemPayload = ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'review_item',
            'source_type' => 'Review',
            'source_id' => null,
            'external_task_id' => 'review-json-task',
            'external_object_id' => 'review-from-response',
            'payload_hash' => 'review-json-hash',
            'payload_json' => [
                'review_id' => 'review-from-response',
                'review_text' => 'Stored item payload',
            ],
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => 'review-from-response',
            'source_payload_hash' => $itemPayload->payload_hash,
        ]);

        $this->actingAs($user);

        $response = $this->get(route('dashboard.advanced-monitoring.json', [
            'tenant' => $tenant->uuid,
            'type' => 'review-sync-run',
            'record' => $syncRun->id,
        ]));

        $response->assertSuccessful();
        $response->assertHeader('Content-Type', 'application/json; charset=UTF-8');

        $content = $response->getContent();
        $this->assertStringContainsString('"location": "JSON Review Location"', $content);
        $this->assertStringContainsString('"type": "review_import_history"', $content);
        $this->assertStringContainsString('"parent_record": {', $content);
        $this->assertStringContainsString('"related_records": {', $content);
        $this->assertStringContainsString('"response_json": {', $content);
        $this->assertStringContainsString('"response_data": {', $content);
        $this->assertStringContainsString('Stored response review', $content);
        $this->assertStringContainsString('review-from-response', $content);
        $this->assertStringContainsString('"imported_reviews": {', $content);
        $this->assertStringContainsString('[redacted]', $content);
        $this->assertStringContainsString('[truncated]', $content);
        $this->assertStringContainsString('visible', $content);
        $this->assertStringNotContainsString('secret-key', $content);
        $this->assertStringNotContainsString('Bearer secret', $content);
    }

    public function test_advanced_monitoring_json_route_includes_profile_snapshot_and_redacts_sensitive_fields(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'JSON Profile Location']);
        $snapshot = BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.6,
            'review_count' => 1200,
            'raw_payload' => [
                'refresh_token' => 'secret-refresh',
                'public_metric' => 44,
            ],
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->forSnapshot($snapshot)->create([
            'raw_task_id' => 'profile-json-task',
            'metadata' => [
                'credential' => 'private-credential',
            ],
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'business_profile_task_get_response',
            'source_type' => 'BusinessProfileSyncRun',
            'source_id' => $syncRun->id,
            'external_task_id' => 'profile-json-task',
            'payload_json' => [
                'tasks' => [[
                    'data' => ['function' => 'my_business_info'],
                    'result' => [[
                        'items' => [
                            ['title' => 'Stored Profile', 'phone' => '+15555550123'],
                        ],
                    ]],
                ]],
            ],
        ]);

        $this->actingAs($user);

        $content = $this->get(route('dashboard.advanced-monitoring.json', [
            'tenant' => $tenant->uuid,
            'type' => 'business-profile-sync-run',
            'record' => $syncRun->id,
        ]))
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('"type": "google_profile_data_update"', $content);
        $this->assertStringContainsString('"parent_record": {', $content);
        $this->assertStringContainsString('"response_json": {', $content);
        $this->assertStringContainsString('"response_data": {', $content);
        $this->assertStringContainsString('"profile_snapshot": {', $content);
        $this->assertStringContainsString('"rating": 4.6', $content);
        $this->assertStringContainsString('"review_count": 1200', $content);
        $this->assertStringContainsString('Stored Profile', $content);
        $this->assertStringContainsString('stored_profile_fields', $content);
        $this->assertStringContainsString('"public_metric": 44', $content);
        $this->assertStringContainsString('[redacted]', $content);
        $this->assertStringNotContainsString('secret-refresh', $content);
        $this->assertStringNotContainsString('private-credential', $content);
    }

    public function test_advanced_monitoring_json_route_includes_live_check_parent_and_enforces_tenant_scope(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'JSON Live Location']);
        $liveCheck = LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'completed',
            'task_id' => 'live-json-task',
            'last_checked_at' => now(),
            'metadata' => [
                'result_count' => 2,
                'access_token' => 'secret-access',
            ],
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'location_seo_event_search_task_get_response',
            'external_task_id' => 'live-json-task',
            'payload_json' => [
                'tasks' => [[
                    'data' => ['keyword' => 'events near location'],
                    'result' => [[
                        'items' => [
                            ['title' => 'Stored live event', 'url' => 'https://example.test/event'],
                        ],
                    ]],
                ]],
            ],
        ]);
        $foreignLiveCheck = LocationSeoProviderTask::factory()->create();

        $this->actingAs($user);

        $content = $this->get(route('dashboard.advanced-monitoring.json', [
            'tenant' => $tenant->uuid,
            'type' => 'google-live-check',
            'record' => $liveCheck->id,
        ]))
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('"type": "google_live_check"', $content);
        $this->assertStringContainsString('"parent_record": {', $content);
        $this->assertStringContainsString('"response_json": {', $content);
        $this->assertStringContainsString('"response_data": {', $content);
        $this->assertStringContainsString('"result_summary": "Google data found"', $content);
        $this->assertStringContainsString('Stored live event', $content);
        $this->assertStringContainsString('[redacted]', $content);
        $this->assertStringNotContainsString('secret-access', $content);

        $this->withExceptionHandling()
            ->get(route('dashboard.advanced-monitoring.json', [
                'tenant' => $tenant->uuid,
                'type' => 'google-live-check',
                'record' => $foreignLiveCheck->id,
            ]))
            ->assertNotFound();
    }

    public function test_advanced_monitoring_json_reports_when_full_response_payload_is_not_stored(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_task_id' => 'missing-response-task',
        ]);

        $this->actingAs($user);

        $content = $this->get(route('dashboard.advanced-monitoring.json', [
            'tenant' => $tenant->uuid,
            'type' => 'review-sync-run',
            'record' => $syncRun->id,
        ]))
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('No stored full response JSON found for this record.', $content);
    }

    public function test_advanced_monitoring_json_route_requires_authentication_and_authorization(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $this->withExceptionHandling()
            ->get(route('dashboard.advanced-monitoring.json', [
                'tenant' => $tenant->uuid,
                'type' => 'review-sync-run',
                'record' => $syncRun->id,
            ]))
            ->assertRedirect();

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);

        $this->withExceptionHandling()
            ->get(route('dashboard.advanced-monitoring.json', [
                'tenant' => $tenant->uuid,
                'type' => 'review-sync-run',
                'record' => $syncRun->id,
            ]))
            ->assertForbidden();
    }

    /**
     * @param  class-string  $class
     */
    private function source(string $class): string
    {
        return file_get_contents((new ReflectionClass($class))->getFileName());
    }
}
