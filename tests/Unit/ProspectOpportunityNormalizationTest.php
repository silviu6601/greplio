<?php

namespace Tests\Unit;

use App\Services\Prospects\ProspectReportService;
use ReflectionMethod;
use Tests\TestCase;

class ProspectOpportunityNormalizationTest extends TestCase
{
    public function test_review_opportunity_is_not_mapped_to_photo_upload_by_median_word(): void
    {
        $normalized = $this->normalize([
            'field' => 'reviews',
            'title' => 'Strengthen genuine review momentum (gap vs selected comparator median)',
            'observed' => 'The business has 2889 public reviews in this snapshot.',
            'evidence_keys' => ['public_observation.review_count', 'deterministic_comparison.review_count'],
            'action_key' => null,
        ]);

        $this->assertSame('reviews', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_amenity_terms_map_to_attributes_not_services(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add customer-facing amenities/services (WiFi, patio)',
            'observed' => 'The website mentions free WiFi and patio space.',
            'evidence_keys' => ['public_observation.services', 'website.abc'],
            'action_key' => 'confirm_services',
        ]);

        $this->assertSame('attributes', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_prepared_values_pass_through_normalization(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add individual dental services',
            'observed' => 'The public service list is empty.',
            'action_key' => 'confirm_services',
            'prepared_services' => [
                ['name' => 'Emergency Dentistry', 'description' => 'Same-day relief for dental pain and injuries.'],
            ],
        ]);

        $this->assertSame('service_list', $normalized['field']);
        $this->assertSame('confirm_services', $normalized['action_key']);
        $this->assertCount(1, $normalized['prepared_services']);
        $this->assertSame('Emergency Dentistry', $normalized['prepared_services'][0]['name']);
    }

    public function test_review_text_in_media_field_maps_to_reviews(): void
    {
        $normalized = $this->normalize([
            'field' => 'media',
            'title' => 'Strengthen genuine review momentum',
            'observed' => 'The business has 2889 public reviews in this snapshot.',
            'evidence_keys' => ['public_observation.review_count'],
            'action_key' => 'upload_business_photo',
        ]);

        $this->assertSame('reviews', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_confirmation_instructions_are_removed_from_prepared_service_descriptions(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add individual dental services',
            'observed' => 'The public service list is empty.',
            'action_key' => 'confirm_services',
            'prepared_services' => [
                ['name' => 'Teeth Cleanings', 'description' => 'Routine cleanings (confirm availability at the Loop location).'],
                ['name' => 'Dental Implants', 'description' => 'Dental implant treatment (confirm availability).'],
            ],
        ]);

        $this->assertCount(2, $normalized['prepared_services']);
        $this->assertNull($normalized['prepared_services'][0]['description']);
        $this->assertNull($normalized['prepared_services'][1]['description']);
    }

    public function test_retail_products_map_to_products_not_services(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add Services/Products to the public listing',
            'observed' => 'The description mentions costumes, party supplies and souvenirs.',
            'action_key' => 'confirm_services',
        ]);

        $this->assertSame('products', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_amenity_named_services_are_dropped_from_prepared_services(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add individual services',
            'observed' => 'The service list is empty.',
            'action_key' => 'confirm_services',
            'prepared_services' => [
                ['name' => 'Wi-Fi', 'description' => 'Complimentary guest Wi-Fi.'],
                ['name' => 'Espresso Drinks', 'description' => 'Handcrafted espresso beverages.'],
            ],
        ]);

        $this->assertCount(1, $normalized['prepared_services']);
        $this->assertSame('Espresso Drinks', $normalized['prepared_services'][0]['name']);
    }

    public function test_maps_discoverability_text_maps_to_search_visibility(): void
    {
        $normalized = $this->normalize([
            'field' => 'attributes',
            'title' => 'Address sampled Maps discoverability gaps for broad Chicago queries',
            'observed' => 'Not observed within the top 20 for three queries.',
            'action_key' => null,
        ]);

        $this->assertSame('search_visibility', $normalized['field']);
    }

    public function test_public_phone_without_prepared_value_is_dropped(): void
    {
        $final = $this->finalize([
            'field' => 'primary_phone',
            'title' => 'Add a publicly visible phone number',
            'observed' => 'No phone number was available in the selected public data.',
            'evidence_keys' => ['public_observation.phone'],
            'action_key' => 'confirm_primary_phone',
        ], []);

        $this->assertNull($final);
    }

    public function test_service_list_navigation_advice_without_prepared_services_is_dropped(): void
    {
        $final = $this->finalize([
            'field' => 'service_list',
            'title' => 'Avoid adding non-service website headings as Services',
            'observed' => 'Website headings include navigation and UI labels.',
            'evidence_keys' => ['public_observation.services', 'website.abc'],
            'action_key' => null,
        ], []);

        $this->assertNull($final);
    }

    public function test_review_text_in_description_field_is_reclassified_to_reviews(): void
    {
        $normalized = $this->normalize([
            'field' => 'business_description',
            'title' => 'Leverage strong review volume advantage in customer-facing copy',
            'observed' => 'The listing shows 8,582 reviews with a 4.7 rating.',
            'action_key' => 'confirm_business_description',
        ]);

        $this->assertSame('reviews', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_services_section_text_maps_to_service_list_not_attributes(): void
    {
        $normalized = $this->normalize([
            'field' => 'attributes',
            'title' => 'Expand Services section beyond “Appointment”',
            'observed' => 'Only one service item is visible: Appointment.',
            'action_key' => null,
        ]);

        $this->assertSame('service_list', $normalized['field']);
        $this->assertSame('confirm_services', $normalized['action_key']);
    }

    public function test_services_products_title_does_not_map_to_products(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add a services/products list to the profile',
            'observed' => 'The services list is empty in the public snapshot.',
            'action_key' => 'confirm_services',
        ]);

        $this->assertSame('service_list', $normalized['field']);
    }

    public function test_evidence_meta_service_descriptions_are_nulled(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add individual services',
            'observed' => 'The service list is empty.',
            'action_key' => 'confirm_services',
            'prepared_services' => [
                ['name' => 'Furnace Repair', 'description' => 'Furnace repair services referenced on the site under Furnace Repairs.'],
                ['name' => 'AC Repair', 'description' => 'Fast and reliable air conditioning repair for Chicago homes.'],
            ],
        ]);

        $this->assertCount(1, $normalized['prepared_services']);
        $this->assertSame('AC Repair', $normalized['prepared_services'][0]['name']);
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function normalize(array $opportunity): array
    {
        $method = new ReflectionMethod(ProspectReportService::class, 'normalizePublicOpportunity');
        $method->setAccessible(true);

        return $method->invoke(app(ProspectReportService::class), $opportunity);
    }

    /**
     * @param  array<string, mixed>  $websiteEvidence
     */
    private function finalize(array $opportunity, array $websiteEvidence): ?array
    {
        $method = new ReflectionMethod(ProspectReportService::class, 'finalizePublicOpportunity');
        $method->setAccessible(true);

        return $method->invoke(app(ProspectReportService::class), $opportunity, $websiteEvidence, [
            'business_name' => 'Example Business',
            'category' => 'Service provider',
            'address' => '123 Main St, Example City, IL 60601',
        ]);
    }
}
