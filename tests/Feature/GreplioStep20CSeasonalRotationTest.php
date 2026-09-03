<?php

namespace Tests\Feature;

use App\Constants\GreplioVisual;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use Illuminate\Support\Carbon;

/**
 * Step 20C minor refinement: date/hemisphere/climate-driven seasonal context
 * and deterministic visual variety rotation for consecutive posts.
 */
class GreplioStep20CSeasonalRotationTest extends FeatureTest
{
    public function test_december_winter_holiday_post_never_uses_autumn_or_pumpkin_direction(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation([
            'city' => 'Chicago',
            'state' => 'IL',
            'country' => 'US',
        ]);
        $post = $this->managerPost(
            $tenant,
            $location,
            'Winter dental checkup reminder before the holidays.',
            scheduledFor: '2026-12-15 10:00:00',
        );

        $context = $this->visual()->contextFor($post, $tenant);
        $direction = $this->visual()->visualDirection($post, $tenant);
        $lower = strtolower($direction);

        $this->assertSame(GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('winter seasonal', (string) $context['season']);
        $this->assertStringContainsString('winter seasonal holiday decor', strtolower((string) $context['scene']));
        $this->assertStringContainsString('never a decorated office', strtolower((string) $context['scene']));
        foreach (['pumpkin', 'autumn', 'harvest', 'fall leaves'] as $needle) {
            $this->assertStringNotContainsString($needle, $lower);
            $this->assertStringNotContainsString($needle, strtolower((string) $context['scene']));
        }
        $this->assertStringContainsString('generic editorial lifestyle subject', $lower);
    }

    public function test_october_autumn_seasonal_post_may_use_autumn_context(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation([
            'city' => 'Chicago',
            'state' => 'IL',
            'country' => 'US',
        ]);
        $post = $this->managerPost(
            $tenant,
            $location,
            'Seasonal dental checkup reminder',
            type: 'seasonal_content',
            suggestedDate: '2026-10-15',
        );

        $context = $this->visual()->contextFor($post, $tenant);
        $direction = $this->visual()->visualDirection($post, $tenant);

        $this->assertSame(GreplioVisual::ARCHETYPE_SEASONAL_LIFESTYLE, $context['visual_archetype']);
        $this->assertStringContainsString('autumn seasonal', (string) $context['season']);
        $this->assertStringContainsString('autumn seasonal decor', strtolower((string) $context['scene']));
        $this->assertStringContainsString('autumn', strtolower($direction));
    }

    public function test_warm_climate_winter_does_not_automatically_add_snow(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation([
            'city' => 'Miami',
            'state' => 'FL',
            'country' => 'US',
        ]);
        $post = $this->managerPost(
            $tenant,
            $location,
            'Winter dental checkup reminder.',
            scheduledFor: '2026-12-15 10:00:00',
        );

        $context = $this->visual()->contextFor($post, $tenant);
        $direction = $this->visual()->visualDirection($post, $tenant);
        $lower = strtolower($direction);

        $this->assertStringContainsString('winter seasonal', (string) $context['season']);
        $this->assertStringContainsString('warm-climate interpretation', strtolower((string) $context['scene']));
        $this->assertStringContainsString('warm natural daylight', $lower);
        foreach (['snow', 'snowy', 'snowfall', 'ski', 'ice rink'] as $needle) {
            $this->assertStringNotContainsString($needle, $lower);
        }
    }

    public function test_southern_hemisphere_december_uses_summer_not_winter(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation([
            'city' => 'Sydney',
            'state' => 'NSW',
            'country' => 'AU',
        ]);
        $post = $this->managerPost(
            $tenant,
            $location,
            'Seasonal dental checkup reminder',
            type: 'seasonal_content',
            suggestedDate: '2026-12-10',
        );

        $context = $this->visual()->contextFor($post, $tenant);

        $this->assertStringContainsString('summer seasonal', (string) $context['season']);
        $this->assertStringContainsString('summer', strtolower((string) $context['scene']));
        $this->assertStringNotContainsString('winter seasonal', (string) $context['season']);
    }

    public function test_consecutive_similar_dental_posts_rotate_visual_composition(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $text = 'Professional dental cleaning keeps your smile feeling fresh and healthy.';
        $first = $this->managerPost($tenant, $location, $text);
        $second = $this->managerPost($tenant, $location, $text);

        $firstContext = $this->visual()->contextFor($first, $tenant);
        $secondContext = $this->visual()->contextFor($second, $tenant);

        $this->assertNotSame($firstContext['visual_variant'], $secondContext['visual_variant']);
        $this->assertNotSame($firstContext['visual_archetype'], $secondContext['visual_archetype']);
        $this->assertNotSame(
            $this->visual()->visualDirection($first, $tenant),
            $this->visual()->visualDirection($second, $tenant),
        );
        $this->assertSame(GreplioVisual::ARCHETYPE_HUMAN_LIFESTYLE, $firstContext['visual_archetype']);
        $this->assertSame(GreplioVisual::ARCHETYPE_HUMAN_PORTRAIT, $secondContext['visual_archetype']);
    }

    public function test_rotation_never_introduces_clinic_or_tools(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $text = 'Professional dental cleaning keeps your smile feeling fresh and healthy.';
        $variants = [];
        $scenes = [];

        for ($i = 0; $i < 6; $i++) {
            $post = $this->managerPost($tenant, $location, $text);
            $context = $this->visual()->contextFor($post, $tenant);
            $variants[] = (string) $context['visual_variant'];
            $sceneAndSubject = strtolower((string) $context['subject'].' '.$context['scene']);
            $scenes[] = strtolower((string) $context['scene']);

            foreach (['dental chair', 'operatory', 'treatment room', 'instruments', 'tooth model', 'x-ray', 'scrubs', 'clinic', 'implant model'] as $needle) {
                $this->assertStringNotContainsString($needle, $sceneAndSubject);
            }
        }

        $this->assertGreaterThanOrEqual(4, count(array_unique($variants)));
        $this->assertGreaterThanOrEqual(4, count(array_unique($scenes)));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantWithDentalLocation(array $attributes = []): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Dental Practice',
            'city' => 'Miami',
            'state' => 'FL',
            'country' => 'US',
        ], $attributes));
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dentist',
        ]);

        return [$tenant, $location];
    }

    private function managerPost(
        Tenant $tenant,
        Location $location,
        string $text,
        string $type = 'google_post',
        ?string $scheduledFor = null,
        ?string $suggestedDate = null,
    ): LocationSeoSuggestion {
        return LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => $type,
            'priority' => 'medium',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Test dental post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'scheduled_for' => $scheduledFor !== null ? Carbon::parse($scheduledFor) : null,
            'suggested_posting_date' => $suggestedDate !== null ? Carbon::parse($suggestedDate) : null,
            'post_source_record_id' => 999999,
        ]);
    }

    private function visual(): GoogleContentManagerVisualServices
    {
        return app(GoogleContentManagerVisualServices::class);
    }
}
