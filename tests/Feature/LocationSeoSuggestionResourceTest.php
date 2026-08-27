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

    public function test_summary_widget_shows_curated_customer_counts(): void
    {
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('Best content ideas', $widgetView);
        $this->assertStringContainsString('Ready for a post', $widgetView);
        $this->assertStringContainsString('Verify first', $widgetView);
        $this->assertStringNotContainsString('Profile improvements', $widgetView);
        $this->assertStringNotContainsString('total active across all runs', $widgetView);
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

    // ── Hotfix: empty content display ───────────────────────

    public function test_why_it_matters_full_returns_untruncated_reason(): void
    {
        $longReason = 'Service is a positive review topic but also appears among low-rating issues, alongside wait time. A measured post should acknowledge the feedback without making unverified promises.';

        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'reason' => $longReason,
            'status' => 'suggested',
        ]);

        $resourceClass = LocationSeoSuggestionResource::class;
        $ref = new ReflectionClass($resourceClass);
        $method = $ref->getMethod('whyItMattersFull');
        $method->setAccessible(true);
        $result = $method->invoke(null, $suggestion);

        $this->assertSame($longReason, $result, 'whyItMattersFull must return the full untruncated reason.');
    }

    public function test_why_it_matters_still_truncates_for_table_column(): void
    {
        $longReason = 'Service is a positive review topic but also appears among low-rating issues, alongside wait time. A measured post should acknowledge the feedback without making unverified promises.';

        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'reason' => $longReason,
            'status' => 'suggested',
        ]);

        $resourceClass = LocationSeoSuggestionResource::class;
        $ref = new ReflectionClass($resourceClass);
        $method = $ref->getMethod('whyItMatters');
        $method->setAccessible(true);
        $result = $method->invoke(null, $suggestion);

        // The truncated result must be <= 80 characters
        $this->assertLessThanOrEqual(80, mb_strlen($result), 'whyItMatters must still truncate for table column.');
        // Must not contain the full text
        $this->assertNotSame($longReason, $result, 'whyItMatters must truncate the reason.');
    }

    public function test_why_it_matters_full_uses_fallback_when_reason_is_null(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'reason' => null,
            'status' => 'suggested',
        ]);

        $resourceClass = LocationSeoSuggestionResource::class;
        $ref = new ReflectionClass($resourceClass);
        $method = $ref->getMethod('whyItMattersFull');
        $method->setAccessible(true);
        $result = $method->invoke(null, $suggestion);

        $this->assertSame('Customer themes make authentic, trustworthy content.', $result);
    }

    public function test_next_step_shows_no_content_message_when_post_text_is_empty(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'suggested_post_text' => null,
            'status' => 'suggested',
        ]);

        $resourceClass = LocationSeoSuggestionResource::class;
        $ref = new ReflectionClass($resourceClass);
        $method = $ref->getMethod('nextStep');
        $method->setAccessible(true);
        $result = $method->invoke(null, $suggestion);

        $this->assertStringContainsString('No ready-to-copy', $result);
    }

    public function test_next_step_shows_copy_message_when_post_text_is_filled(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'suggested_post_text' => 'Some valid post text here.',
            'status' => 'suggested',
        ]);

        $resourceClass = LocationSeoSuggestionResource::class;
        $ref = new ReflectionClass($resourceClass);
        $method = $ref->getMethod('nextStep');
        $method->setAccessible(true);
        $result = $method->invoke(null, $suggestion);

        $this->assertStringContainsString('Copy the post', $result);
    }

    public function test_detail_modal_variables_set_for_empty_content(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'suggested_post_text' => null,
            'suggested_post_short_text' => null,
            'suggested_article_text' => null,
            'suggested_photo_brief' => null,
            'suggested_article_outline' => null,
            'suggested_keywords' => null,
            'suggested_hashtags' => null,
            'suggested_local_keywords' => null,
            'suggested_cta' => null,
            'seo_score' => 82,
            'seo_notes' => ['Keep the message helpful.'],
        ]);

        $rendered = view('filament.dashboard.location-seo-suggestions.details', [
            'record' => $suggestion->loadMissing(['location', 'eventOpportunity']),
            'postTextId' => 'test-post',
            'shortTextId' => 'test-short',
            'articleTextId' => 'test-article',
            'photoBriefId' => 'test-photo',
            'articleOutlineId' => 'test-outline',
            'recommendedAction' => 'Publish a review-supported Google post',
            'whyItMatters' => 'Customer themes make authentic, trustworthy content.',
            'nextStep' => 'No ready-to-copy post text. Regenerate or review the suggestion.',
        ])->render();

        // Should show the no-content fallback message
        $this->assertStringContainsString(
            'No ready-to-copy content is available for this suggestion.',
            $rendered
        );

        // Should NOT show Google Business Profile post heading
        $this->assertStringNotContainsString(
            'Google Business Profile post',
            $rendered
        );

        // Should NOT show SEO support section (hasSeoContent=true but hasAnyCopyContent=false)
        $this->assertStringNotContainsString(
            'SEO support',
            $rendered
        );

        // Should NOT show Short version heading
        $this->assertStringNotContainsString(
            'Short version',
            $rendered
        );

        // Should NOT show Article / blog version heading
        $this->assertStringNotContainsString(
            'Article / blog version',
            $rendered
        );

        // Should NOT show Photo brief heading
        $this->assertStringNotContainsString(
            'Photo brief',
            $rendered
        );
    }

    public function test_detail_modal_renders_content_sections_when_post_text_exists(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'review_driven_content',
            'suggested_post_text' => 'Check out our fresh menu items this week.',
            'suggested_post_short_text' => 'Fresh menu items this week.',
            'suggested_article_text' => 'Our restaurant introduces new seasonal dishes.',
            'suggested_photo_brief' => 'A bright photo of the new dish presentation.',
            'suggested_keywords' => ['restaurant', 'menu'],
            'suggested_hashtags' => ['#LocalEats'],
        ]);

        $rendered = view('filament.dashboard.location-seo-suggestions.details', [
            'record' => $suggestion->loadMissing(['location', 'eventOpportunity']),
            'postTextId' => 'test-post',
            'shortTextId' => 'test-short',
            'articleTextId' => 'test-article',
            'photoBriefId' => 'test-photo',
            'articleOutlineId' => 'test-outline',
            'recommendedAction' => 'Publish a review-supported Google post',
            'whyItMatters' => 'Customer themes make authentic, trustworthy content.',
            'nextStep' => 'Copy the post, publish manually, mark completed.',
        ])->render();

        // Should show these sections
        $this->assertStringContainsString('Google Business Profile post', $rendered);
        $this->assertStringContainsString('Short version', $rendered);
        $this->assertStringContainsString('Article / blog version', $rendered);
        $this->assertStringContainsString('Photo brief', $rendered);
        $this->assertStringContainsString('SEO support', $rendered);

        // Should NOT show the empty-content fallback
        $this->assertStringNotContainsString(
            'No ready-to-copy content is available for this suggestion.',
            $rendered
        );
    }

    public function test_profile_optimization_shows_seo_support_without_copy_content(): void
    {
        // Profile optimization suggestions legitimately have no copy text
        // but may have SEO metadata — they should still show SEO support
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'profile_optimization',
            'suggested_post_text' => null,
            'suggested_post_short_text' => null,
            'suggested_article_text' => null,
            'suggested_photo_brief' => null,
            'suggested_keywords' => ['restaurant', 'jersey city'],
            'seo_score' => 85,
        ]);

        $rendered = view('filament.dashboard.location-seo-suggestions.details', [
            'record' => $suggestion->loadMissing(['location', 'eventOpportunity']),
            'postTextId' => 'test-post',
            'shortTextId' => 'test-short',
            'articleTextId' => 'test-article',
            'photoBriefId' => 'test-photo',
            'articleOutlineId' => 'test-outline',
            'recommendedAction' => 'Add website to Google Business Profile',
            'whyItMatters' => 'Incomplete profiles rank lower in local search.',
            'nextStep' => 'Confirm the field value and update manually in Google.',
        ])->render();

        // Profile opt should show SEO support even without copy content
        $this->assertStringContainsString('SEO support', $rendered);

        // Should show Manual update required section (since isProfileOpt and no post content)
        $this->assertStringContainsString('Manual update required', $rendered);
    }
}
