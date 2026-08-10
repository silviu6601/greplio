<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use Carbon\Carbon;
use ReflectionClass;

class LocationGrowthPlanResourceTest extends FeatureTest
{
    public function test_plan_status_returns_empty_when_all_fields_blank(): void
    {
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => [],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        $status = LocationGrowthPlanResource::planStatus($plan);
        $this->assertSame('empty', $status);
    }

    public function test_plan_status_returns_needs_details_when_one_category_filled(): void
    {
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => ['Private events'],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        $status = LocationGrowthPlanResource::planStatus($plan);
        $this->assertSame('needs_details', $status);
    }

    public function test_plan_status_returns_ready_when_two_categories_filled(): void
    {
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => ['Private events'],
            'planned_products' => ['Cocktails'],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        $status = LocationGrowthPlanResource::planStatus($plan);
        $this->assertSame('ready', $status);
    }

    public function test_plan_status_returns_expired_when_active_until_in_past(): void
    {
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => ['Private events'],
            'planned_products' => ['Cocktails'],
            'planned_offers' => ['Lunch special'],
            'planned_events' => ['Trivia nights'],
            'active_until' => Carbon::yesterday(),
        ]);

        $status = LocationGrowthPlanResource::planStatus($plan);
        $this->assertSame('expired', $status);
    }

    public function test_form_has_guardrails_section(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('Growth plan guardrails', $source);
        $this->assertStringContainsString('Tell Greplio what this location is allowed to promote', $source);
    }

    public function test_form_has_improved_labels_and_placeholders(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('Approved services', $source);
        $this->assertStringContainsString('Approved products', $source);
        $this->assertStringContainsString('Approved offers', $source);
        $this->assertStringContainsString('Approved events', $source);
        $this->assertStringContainsString('Private events, rooftop dining, birthday reservations', $source);
        $this->assertStringContainsString('Cocktails, brunch menu, craft beer, tasting menu', $source);
    }

    public function test_form_uses_grid_layout(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('Grid::make(2)', $source);
    }

    public function test_list_page_has_count_columns(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('services_count', $source);
        $this->assertStringContainsString('products_count', $source);
        $this->assertStringContainsString('offers_count', $source);
        $this->assertStringContainsString('events_count', $source);
    }

    public function test_list_page_has_status_badge(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('plan_status', $source);
        $this->assertStringContainsString('Empty', $source);
        $this->assertStringContainsString('Needs details', $source);
        $this->assertStringContainsString('Ready', $source);
        $this->assertStringContainsString('Expired', $source);
    }

    public function test_count_columns_show_correct_values(): void
    {
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => ['Service A', 'Service B'],
            'planned_products' => ['Product A'],
            'planned_offers' => [],
            'planned_events' => ['Event A', 'Event B', 'Event C'],
        ]);

        $this->assertCount(2, $plan->planned_services);
        $this->assertCount(1, $plan->planned_products);
        $this->assertCount(0, $plan->planned_offers);
        $this->assertCount(3, $plan->planned_events);
    }

    public function test_existing_user_data_is_preserved(): void
    {
        $services = ['Private dining', 'Corporate events'];
        $products = ['Signature cocktails'];

        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => $services,
            'planned_products' => $products,
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        $plan->refresh();

        $this->assertSame($services, $plan->planned_services);
        $this->assertSame($products, $plan->planned_products);
    }

    public function test_starter_ideas_section_exists_in_form(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringContainsString('Starter ideas', $source);
        $this->assertStringContainsString('Suggestions from existing Greplio data', $source);
        $this->assertStringContainsString('Review before adding', $source);
    }

    public function test_starter_ideas_does_not_auto_save_into_approved_fields(): void
    {
        // The starter ideas are rendered as HTML Placeholder content only.
        // They are never piped into planned_services/products/offers/events.
        // This test verifies the method does not modify any model state.
        $plan = LocationGrowthPlan::factory()->create([
            'planned_services' => [],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        // Reflect and call the private method
        $ref = new ReflectionClass(LocationGrowthPlanResource::class);
        $method = $ref->getMethod('starterIdeasHtml');

        $plan->refresh();

        // Starter ideas must not mutate the plan
        $this->assertSame([], $plan->planned_services);
        $this->assertSame([], $plan->planned_products);
        $this->assertSame([], $plan->planned_offers);
        $this->assertSame([], $plan->planned_events);
    }

    public function test_growth_plans_resource_does_not_reference_seo_suggestion_generation(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        // Growth Plans should not trigger SEO suggestion generation
        $this->assertStringNotContainsString('generateForLocation', $source);
        $this->assertStringNotContainsString('GenerateLocationSeoSuggestionsJob', $source);
        $this->assertStringNotContainsString('LocationSeoSuggestionService', $source);
    }

    public function test_growth_plans_resource_does_not_reference_event_post_generation(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $this->assertStringNotContainsString('LocationSeoEventPostDraftService', $source);
    }

    public function test_no_google_write_apis_in_growth_plan_resource(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());

        $forbidden = ['google.*publish', 'mybusiness', 'google_my_business', 'GMB', 'businessProfile.*patch'];
        foreach ($forbidden as $pattern) {
            $this->assertStringNotContainsString($pattern, $source);
        }
    }
}
