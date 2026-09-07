<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostDynamicFactPolicy;
use App\Services\Greplio\GreplioContentFamilyDiversityService;
use Illuminate\Support\Carbon;

/**
 * Step 20N.1 — content-family diversity + dynamic fact hygiene.
 */
class GreplioContentDiversityStep20N1Test extends FeatureTest
{
    public function test_candidate_families_are_classified_deterministically(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $feedback = $this->suggestion('Thank customers for review feedback', 'review_driven_content');
        $planning = $this->suggestion('Set clear visit expectations before guests arrive', 'google_post');
        $profile = $this->suggestion('Replace test posts with a useful profile message', 'google_post');

        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $service->classify($feedback)['family']);
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $service->classify($planning)['family']);
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_BUSINESS_INFORMATION, $service->classify($profile)['family']);
    }

    public function test_recent_same_family_penalty_prefers_visit_planning_alternative(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Rooftop Bars NYC', 'bar');
        $this->draft($location, 'Thank guests for feedback about service', 'review_driven_content');
        $feedback = $this->suggestion('Share a service-and-atmosphere feedback update', 'review_driven_content');
        $planning = $this->suggestion('Plan a celebration and check current details before visiting', 'google_post');

        $ranked = app(GreplioContentFamilyDiversityService::class)->rankCandidates($location, collect([$feedback, $planning]));
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $ranked->first()['family']);
    }

    public function test_stronger_grounded_candidate_still_wins_despite_diversity(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Berăria Veche', 'restaurant');
        $this->draft($location, 'Thank customers for feedback about service', 'review_driven_content');
        $strongFeedback = $this->suggestion('Highlight guest-valued service and atmosphere from reviews', 'review_driven_content', 'rich grounded evidence');
        $weakPlanning = $this->suggestion('Conditional World Food Day menu post — verify before publishing', 'seasonal_content', 'thin');

        $ranked = app(GreplioContentFamilyDiversityService::class)->rankCandidates($location, collect([$strongFeedback, $weakPlanning]));
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $ranked->first()['family']);
    }

    public function test_review_only_evidence_can_still_win(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'La Umbreluțe', 'bar');
        $this->draft($location, 'Thank guests for feedback about service', 'review_driven_content');
        $only = $this->suggestion('Thank customers for their feedback', 'review_driven_content');

        $ranked = app(GreplioContentFamilyDiversityService::class)->rankCandidates($location, collect([$only]));
        $this->assertSame(1, $ranked->count());
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $ranked->first()['family']);
    }

    public function test_review_evidence_can_support_non_feedback_family(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $candidate = $this->suggestion('Address wait-time expectations from review feedback', 'review_driven_content');
        $this->assertSame(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING, $service->classify($candidate)['family']);
    }

    public function test_batch_concentration_detection(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $high = $service->batchConcentration([
            GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK,
            GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK,
            GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK,
            GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK,
            GreplioContentFamilyDiversityService::FAMILY_BUSINESS_INFORMATION,
        ]);
        $this->assertSame('HIGH', $high['concentration']);
        $this->assertSame(4, $high['dominant_count']);
    }

    public function test_dynamic_rating_and_review_count_excluded_by_default(): void
    {
        $policy = app(GooglePostDynamicFactPolicy::class);
        $text = "We're grateful for the 4.2-star rating from over 3,600 reviews and look forward to welcoming you.";
        $clean = $policy->sanitize($text);
        $this->assertStringNotContainsString('4.2-star', $clean);
        $this->assertStringNotContainsString('3,600 reviews', $clean);
        $allowed = $policy->sanitize($text, true);
        $this->assertStringContainsString('4.2-star', $allowed);
    }

    public function test_fresh_dynamic_metric_annotation_and_hours_freshness(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify', 'dental_clinic');
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.8,
            'review_count' => 120,
            'work_hours' => ['Monday' => '09:00-17:00'],
            'synced_at' => now(),
        ]);
        $snapshot = BusinessProfileSnapshot::where('location_id', $location->id)->latest('synced_at')->first();
        $policy = app(GooglePostDynamicFactPolicy::class);
        $annotated = $policy->annotate($snapshot);
        $this->assertTrue($annotated['rating']['dynamic_fact']);
        $this->assertTrue($policy->isFresh($annotated, 'rating'));
        $this->assertTrue($policy->freshHours($snapshot));

        $snapshot->forceFill([
            'synced_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ])->save();
        $this->assertFalse($policy->freshHours($snapshot->refresh()));
    }

    public function test_redundant_address_not_repeated_by_default(): void
    {
        $policy = app(GooglePostDynamicFactPolicy::class);
        $text = 'Welcome to our clinic. Visit us at Strada Neculau 2, 700522 for details.';
        $clean = $policy->sanitizeAddresses($text, ['Strada Neculau 2, 700522']);
        $this->assertStringNotContainsString('Strada Neculau 2', $clean);
        $allowed = $policy->sanitizeAddresses($text, ['Strada Neculau 2, 700522'], true);
        $this->assertStringContainsString('Strada Neculau 2', $allowed);
    }

    public function test_customer_value_reason_and_tenant_isolation(): void
    {
        $service = app(GreplioContentFamilyDiversityService::class);
        $this->assertStringContainsString('plan a visit', $service->valueReason(GreplioContentFamilyDiversityService::FAMILY_VISIT_PLANNING));

        $tenantA = $this->createTenant();
        $tenantB = Tenant::factory()->create();
        $locA = $this->location($tenantA, 'Rooftop Bars NYC', 'bar');
        $locB = $this->location($tenantB, 'Dental Clinic Demo Postify', 'dental_clinic');
        $this->draft($locA, 'Thank guests for feedback', 'review_driven_content');
        $this->draft($locB, 'Publish a useful profile information update', 'google_post');

        $familiesA = $service->recentFamilies($locA);
        $familiesB = $service->recentFamilies($locB);
        $this->assertContains(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $familiesA);
        $this->assertNotContains(GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK, $familiesB);
    }

    private function suggestion(string $title, string $type = 'google_post', ?string $evidence = 'evidence notes'): LocationSeoSuggestion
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
            'reason' => $evidence,
            'evidence' => ['reason' => $evidence],
            'post_source_record_id' => 999999,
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
            'scheduled_for' => Carbon::now()->addDay(),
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
