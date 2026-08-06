<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use App\Services\Greplio\LocationSeoSuggestionService;
use ReflectionClass;

class LocationSeoSuggestionResourceTest extends FeatureTest
{
    public function test_default_sort_is_latest_first_then_priority_then_openai_first(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("orderBy('generated_at', 'desc')", $source);
        $this->assertStringContainsString("case when ai_provider like 'openai%' then 0 else 1 end", $source);
    }

    public function test_latest_run_only_and_best_next_actions_filters_exist_default_on(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('latest_run_only', $source);
        $this->assertStringContainsString('best_next_actions', $source);
        $this->assertStringContainsString('LocationSeoSuggestionQueueService', $source);
    }

    public function test_queue_service_limits_max_4_rows_per_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);

        // Create many suggestions for one location
        for ($i = 0; $i < 10; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'local_event_content',
                'priority' => 'high',
                'status' => 'suggested',
                'ai_provider' => 'openai_location_seo_v1',
                'source_event_date' => now()->addDays($i),
                'source_event_title' => "Specific Event {$i}",
                'generated_at' => now(),
            ]);
        }

        $service = app(LocationSeoSuggestionQueueService::class);
        $ids = $service->getDefaultQueueIds($tenant->id, false);

        $items = LocationSeoSuggestion::query()->whereIn('id', $ids)->where('location_id', $location->id)->get();
        $this->assertLessThanOrEqual(4, $items->count());
    }

    public function test_queue_service_excludes_local_event_without_date_from_default(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'source_event_date' => null,
            'source_event_title' => 'Events',
            'generated_at' => now(),
        ]);

        $service = app(LocationSeoSuggestionQueueService::class);
        $ids = $service->getDefaultQueueIds($tenant->id, false);

        $events = LocationSeoSuggestion::query()->whereIn('id', $ids)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'local_event_content')
            ->get();

        $this->assertCount(0, $events);
    }

    public function test_queue_service_prefers_openai_over_fallback(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);

        $fallback = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'rule_based_fallback',
            'suggested_post_text' => 'Fallback text.',
            'generated_at' => now(),
        ]);

        $openai = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'suggested_post_text' => 'OpenAI text.',
            'generated_at' => now()->subHour(),
        ]);

        $service = app(LocationSeoSuggestionQueueService::class);
        $ids = $service->getDefaultQueueIds($tenant->id, false);

        $this->assertContains($openai->id, $ids);
    }

    public function test_consolidated_profile_label_detects_romanian_fields(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);

        $profiles = collect([
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'profile_optimization',
                'title' => 'Completează programul de funcționare și identitate',
                'evidence' => [['source' => 'business_profile', 'detail' => 'Missing field: hours']],
                'generated_at' => now(),
            ]),
        ]);

        $label = app(LocationSeoSuggestionQueueService::class)->consolidatedProfileActionLabel($profiles);
        $this->assertStringContainsString('business hours', $label);
        $this->assertStringNotContainsString('Update profile', $label);
        $this->assertStringNotContainsString('Completeaz', $label);
    }

    public function test_no_lowercase_google_business_profile(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString('google business profile', $source);
        $this->assertStringNotContainsString('Complete Missing Profile Field', $source);
    }

    public function test_fallback_provider_badge_is_danger_color(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("rule_based_fallback' => 'danger'", $source);
    }

    public function test_detail_modal_has_card_layout(): void
    {
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        $this->assertStringContainsString('What to do', $details);
        $this->assertStringNotContainsString('Recommendation Summary', $details);
    }

    public function test_summary_widget_has_best_next_actions_card(): void
    {
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('Best next actions', $widgetView);
        $this->assertStringContainsString('total active across all runs', $widgetView);
    }

    public function test_export_zip_includes_ui_queue_and_recommendation_files(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'suggested_post_text' => 'Test.',
            'generated_at' => now(),
        ]);

        $outputDir = storage_path('app/greplio/exports');
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $service = app(LocationSeoSuggestionAuditExportService::class);
        $path = $service->export(LocationSeoSuggestion::query()->with(['location'])->get(), $tenant->id, $outputDir, ['active_only' => true]);

        $zip = new \ZipArchive;
        $zip->open($path);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }

        foreach (['ui-default-queue.csv', 'ui-default-queue.json', 'latest-run-summary.csv', 'recommendation-quality-review.md', 'suggestions.csv', 'README.md'] as $required) {
            $this->assertContains($required, $files);
        }

        $review = $zip->getFromName('recommendation-quality-review.md');
        $this->assertStringContainsString('default_queue_total', $review);
        $this->assertStringContainsString('max_rows_per_location', $review);
        $this->assertStringContainsString('duplicate_action_label_per_location_count', $review);

        $zip->close();
    }

    public function test_export_command_rejects_missing_tenant(): void
    {
        $this->artisan('greplio:export-location-seo-suggestions-audit')
            ->expectsOutputToContain('Provide a valid --tenant id')
            ->assertExitCode(1);
    }

    public function test_copy_actions_create_audit_events(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'suggested', 'suggested_post_text' => 'Test.']);
        $user = $this->createUser($suggestion->tenant);
        $before = LocationSeoSuggestionEvent::query()->count();

        app(LocationSeoSuggestionService::class)->recordCopyEvent($suggestion, 'copied_post_text', $user);

        $this->assertSame($before + 1, LocationSeoSuggestionEvent::query()->count());
    }

    public function test_reopen_creates_audit_event(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'dismissed']);
        $user = $this->createUser($suggestion->tenant);
        $before = $suggestion->events()->count();

        app(LocationSeoSuggestionService::class)->updateStatus($suggestion, 'suggested', $user);

        $this->assertSame('suggested', $suggestion->refresh()->status);
        $this->assertSame($before + 1, $suggestion->events()->count());
    }

    public function test_queue_excludes_profile_suggestion_when_missing_fields_are_present_in_snapshot(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'TestLocation']);

        // Create a snapshot claiming website is no longer missing
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => [],
            'synced_at' => now(),
        ]);

        // A stale suggestion claiming website is missing
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'profile_optimization',
            'title' => 'Add website to Google Business Profile',
            'ai_provider' => 'openai_location_seo_v1',
            'priority' => 'critical',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $ids = app(LocationSeoSuggestionQueueService::class)->getDefaultQueueIds($tenant->id, false);

        // The stale profile_optimization should be excluded since snapshot says no fields are missing
        $profileItems = LocationSeoSuggestion::whereIn('id', $ids)
            ->where('suggestion_type', 'profile_optimization')
            ->get();

        $this->assertCount(0, $profileItems, 'Stale profile suggestion claiming missing website should be excluded when snapshot says no fields are missing.');
    }
}
