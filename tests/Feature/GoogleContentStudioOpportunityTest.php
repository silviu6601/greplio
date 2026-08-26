<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use ReflectionClass;

class GoogleContentStudioOpportunityTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_post_suggestion_is_categorized_as_post_idea(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
        ]);

        $this->assertTrue($suggestion->isGooglePost());
    }

    public function test_profile_only_suggestion_is_not_post_capable(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'profile_optimization',
        ]);

        $this->assertFalse($suggestion->isGooglePost());
    }

    public function test_best_opportunities_view_is_bounded_and_curated(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 10; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'local_event_content',
                'status' => 'suggested',
                'ai_provider' => 'openai_location_seo_v1',
                'source_event_date' => now()->addDays($i),
                'source_event_title' => "Specific Event {$i}",
                'generated_at' => now(),
            ]);
        }

        $ids = app(LocationSeoSuggestionQueueService::class)->getDefaultQueueIds($tenant->id, true);
        $items = LocationSeoSuggestion::query()->whereIn('id', $ids)->where('location_id', $location->id)->get();

        $this->assertLessThanOrEqual(4, $items->count());
    }

    public function test_event_post_draft_is_excluded_from_opportunities_query(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'event_post_draft',
            'status' => 'suggested',
        ]);

        $bindings = LocationSeoSuggestionResource::getEloquentQuery()->getQuery()->getBindings();
        $this->assertContains('event_post_draft', $bindings);
    }

    public function test_no_provider_badge_in_opportunities_table(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString("->label(__('Provider'))", $source);
        $this->assertStringContainsString("'Best suggestions'", $source);
        $this->assertStringContainsString("'Create Google post'", $source);
        $this->assertStringContainsString('customerCategoryLabel', $source);
    }

    public function test_needs_verification_status_is_supported(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'status' => 'needs_verification',
            'source_event_date' => now()->addDay(),
        ]);

        $this->assertSame('needs_verification', $suggestion->fresh()->status);
    }
}
