<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GreplioContentFamilyDiversityService;

/**
 * Step 20N.2 — content family semantic integrity (source != family).
 */
class GreplioContentFamilySemanticStep20N2Test extends FeatureTest
{
    public function test_source_type_does_not_influence_family(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $fromReviews = $this->suggestion('What to know before a busy-period visit', 'review_driven_content');
        $fromPlanner = $this->suggestion('What to know before a busy-period visit', 'google_post');

        $this->assertSame($service->classify($fromReviews)['family'], $service->classify($fromPlanner)['family']);
        $this->assertContains($service->classify($fromPlanner)['family'], [
            GreplioContentFamilyDiversityService::FAMILY_FAQ_GUIDANCE,
            GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING,
        ]);
    }

    public function test_review_driven_source_maps_to_feedback_when_actually_feedback(): void
    {
        $candidate = $this->suggestion('Highlight the guest experience with a review-theme post', 'review_driven_content');
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family']);
    }

    public function test_review_driven_source_maps_to_guidance_when_actually_guidance(): void
    {
        $candidate = $this->suggestion('FAQ: what to know before a busy-period visit', 'review_driven_content');
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_FAQ_GUIDANCE, app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family']);
    }

    public function test_review_source_cannot_force_feedback_family_for_educational_topic(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $fromReviews = $this->suggestion('Educational guide about understanding guest feedback', 'review_driven_content');
        $fromPlanner = $this->suggestion('Educational guide about understanding guest feedback', 'google_post');

        $this->assertSame($service->classify($fromReviews)['family'], $service->classify($fromPlanner)['family']);
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_EXPERTISE_EDUCATIONAL, $service->classify($fromReviews)['family']);
    }

    public function test_topic_semantics_override_source_metadata_for_highlight(): void
    {
        $candidate = $this->suggestion('Highlight service, food, price, and atmosphere with a current photo', 'review_driven_content');
        $family = app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family'];
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_SERVICE_HIGHLIGHT, $family);
    }

    public function test_service_food_atmosphere_highlight_is_not_visit_planning(): void
    {
        $candidate = $this->suggestion('Highlight service, food, price, and atmosphere with a current photo', 'review_driven_content');
        $this->assertNotSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family']);
    }

    public function test_profile_cadence_topic_is_not_visit_planning(): void
    {
        $candidate = $this->suggestion('Lansați o serie de postări Google pentru profilul fără postări', 'google_post');
        $family = app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family'];
        $this->assertNotSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $family);
        $this->assertContains($family, [
            GreplioContentFamilyDiversityService::FAMILY_BUSINESS_INFORMATION,
            GreplioContentFamilyDiversityService::FAMILY_PROFILE_UPDATE,
        ]);
    }

    public function test_tenant_location_isolation_for_recent_memory(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $tenantA = $this->createTenant();
        $tenantB = Tenant::factory()->create();
        $locA = $this->location($tenantA, 'Rooftop Bars NYC', 'bar');
        $locB = $this->location($tenantB, 'Dental Clinic Demo Postify', 'dental_clinic');
        $this->draft($locA, 'Thank customers for feedback', 'review_driven_content');
        $this->draft($locB, 'Postare educativă generală despre întrebările dentare', 'google_post');

        $this->assertContains(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $service->recentFamilies($locA));
        $this->assertNotContains(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $service->recentFamilies($locB));
    }

    public function test_content_planning_scaffold_does_not_become_visit_planning(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        foreach ([
            'Plan a food-focused World Food Day post',
            'Plan content for World Food Day',
            'Plan an International Coffee Day post with verified details',
        ] as $title) {
            $candidate = $this->suggestion($title, 'seasonal_content');
            $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_SEASONAL_TIMELY, $service->classify($candidate)['family']);
            $this->assertNotSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $service->classify($candidate)['family']);
        }
    }

    public function test_wait_time_guidance_with_event_substring_is_not_event_offer(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        foreach ([
            'Răspunde preventiv la tema timpilor de așteptare',
            'Prevent wait-time frustration with clear expectations',
        ] as $title) {
            $candidate = $this->suggestion($title, 'review_driven_content');
            $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $service->classify($candidate)['family']);
            $this->assertNotSame(GreplioContentFamilyDiversityService::FAMILY_EVENT_OFFER, $service->classify($candidate)['family']);
        }
    }

    public function test_raw_evidence_metadata_never_drives_family(): void
    {
        $candidate = $this->evidenceSuggestion(
            'Postare informativă despre comunicarea cu clinica',
            'Mesaj simplu pentru pacienți care invită la contact direct',
            ['detail' => 'Nu sunt indicate servicii, produse, oferte sau evenimente planificate.'],
        );
        $family = app(GreplioContentFamilyDiversityService::class)->classify($candidate)['family'];
        $this->assertNotSame(GreplioContentFamilyDiversityService::FAMILY_EVENT_OFFER, $family);
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_BUSINESS_INFORMATION, $family);
    }

    public function test_dental_educational_and_seasonal_topics_keep_semantic_families(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $dental = $this->suggestion('Postare educativă generală despre întrebările dentare', 'google_post');
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_EXPERTISE_EDUCATIONAL, $service->classify($dental)['family']);

        $seasonal = $this->suggestion('Ziua Mondială a Alimentației', 'seasonal_content');
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_SEASONAL_TIMELY, $service->classify($seasonal)['family']);
    }

    public function test_diversity_metrics_use_semantic_families(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $corrected = [
            GreplioContentFamilyDiversityService::FAMILY_SEASONAL_TIMELY,
            GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING,
            GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING,
            GreplioContentFamilyDiversityService::FAMILY_SEASONAL_TIMELY,
            GreplioContentFamilyDiversityService::FAMILY_EXPERTISE_EDUCATIONAL,
        ];
        $concentration = $service->batchConcentration($corrected);
        $this->assertSame(3, $concentration['unique_count']);
        $this->assertSame('MEDIUM', $concentration['concentration']);
        $this->assertSame(2, $concentration['dominant_count']);

        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'bar');
        $candidate = $this->suggestion('Plan a food-focused World Food Day post', 'seasonal_content');
        $ranked = $service->rankCandidates($location, collect([$candidate]));
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_SEASONAL_TIMELY, $ranked->first()['family']);
    }

    private function suggestion(string $title, string $type = 'google_post'): LocationSeoSuggestion
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Test Location', 'restaurant');

        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => $type,
            'priority' => 'high',
            'status' => 'suggested',
            'title' => $title,
            'summary' => $title,
            'reason' => 'evidence notes',
            'evidence' => ['reason' => 'evidence notes'],
            'post_source_record_id' => 999999,
        ]);
    }

    private function evidenceSuggestion(string $title, string $summary, array $evidence): LocationSeoSuggestion
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Test Location', 'dental_clinic');

        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'product_service',
            'priority' => 'high',
            'status' => 'suggested',
            'title' => $title,
            'summary' => $summary,
            'reason' => 'Fără afirmații specifice',
            'evidence' => [$evidence],
            'post_source_record_id' => 999997,
        ]);
    }

    private function draft(Location $location, string $title, string $type): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => $type,
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => $title,
            'summary' => $title,
            'suggested_post_text' => $title,
            'scheduled_for' => now()->addDay(),
            'post_source_record_id' => 999998,
        ]);
    }

    private function location(Tenant $tenant, string $name, string $category): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => 'active',
            'city' => 'Iași',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => $category,
            'synced_at' => now(),
        ]);

        return $location;
    }
}
