<?php

namespace Tests\Feature;

use App\Constants\IndustryBusinessType;
use App\Services\Greplio\GoogleContentManagerVisualServices;

/**
 * Business Reality Firewall: every IndustryBusinessType resolves to a bounded
 * conservative visual policy; physical premises, venue views, staff and exact
 * offerings are never AI defaults.
 */
class GoogleBusinessRealityFirewallTest extends FeatureTest
{
    public function test_every_industry_business_type_maps_to_a_bounded_policy(): void
    {
        $service = app(GoogleContentManagerVisualServices::class);
        $values = (new \ReflectionClass(IndustryBusinessType::class))->getConstants();

        $this->assertGreaterThanOrEqual(45, count($values));
        foreach ($values as $key => $value) {
            $spec = $service->industryFirewallSpec((string) $value);
            $this->assertArrayHasKey('risk', $spec, $key);
            $this->assertArrayHasKey('depiction_mode', $spec, $key);
            $this->assertArrayHasKey('environment_specificity', $spec, $key);
            $this->assertContains($spec['risk'], ['LOW', 'MODERATE', 'HIGH']);
            $this->assertNotSame('REAL', $spec['environment_specificity']);
            $this->assertNotSame('REAL_CUSTOMER_MEDIA', $spec['depiction_mode']);
            $this->assertNotEmpty($spec['firewall_instruction']);
        }
    }

    public function test_rooftop_bar_regression_forbids_venue_reality(): void
    {
        $spec = app(GoogleContentManagerVisualServices::class)->industryFirewallSpec(IndustryBusinessType::BAR_PUB);
        $joined = strtolower(implode(' ', $spec['forbidden_extra']));

        $this->assertSame('HIGH', $spec['risk']);
        $this->assertSame('DETAIL_GENERIC', $spec['depiction_mode']);
        $this->assertSame('ABSTRACT', $spec['environment_specificity']);
        foreach (['terrace', 'furniture', 'skyline', 'bar counter', 'staff', 'signage', 'menu items'] as $needle) {
            $this->assertStringContainsString($needle, $joined);
        }
    }

    public function test_dental_regression_allows_smile_but_forbids_clinic(): void
    {
        $spec = app(GoogleContentManagerVisualServices::class)->industryFirewallSpec(IndustryBusinessType::DENTAL);
        $joined = strtolower(implode(' ', $spec['forbidden_extra']));

        $this->assertStringContainsString('clinic environment', $joined);
        $this->assertStringContainsString('treatment room', $joined);
        $this->assertStringContainsString('dentist or staff', $joined);
        $this->assertStringContainsString('patient treatment', $joined);
        $this->assertStringContainsString('natural smile', strtolower((string) $spec['allowed_objects'][0]));
    }

    public function test_hotel_restaurant_real_estate_auto_and_professional_regressions(): void
    {
        $service = app(GoogleContentManagerVisualServices::class);

        $hotel = strtolower(implode(' ', $service->industryFirewallSpec(IndustryBusinessType::HOTEL)['forbidden_extra']));
        $this->assertStringContainsString('hotel room', $hotel);
        $this->assertStringContainsString('property view', $hotel);

        $restaurant = strtolower(implode(' ', $service->industryFirewallSpec(IndustryBusinessType::RESTAURANT)['forbidden_extra']));
        $this->assertStringContainsString('restaurant or cafe interior', $restaurant);
        $this->assertStringContainsString('exact menu item', $restaurant);

        $realEstate = strtolower(implode(' ', $service->industryFirewallSpec(IndustryBusinessType::REAL_ESTATE)['forbidden_extra']));
        $this->assertStringContainsString('specific listing', $realEstate);

        $auto = strtolower(implode(' ', $service->industryFirewallSpec(IndustryBusinessType::AUTO_REPAIR)['forbidden_extra']));
        $this->assertStringContainsString('garage or workshop', $auto);
        $this->assertStringContainsString('customer vehicle', $auto);

        $legal = $service->industryFirewallSpec(IndustryBusinessType::LAW_FIRM);
        $this->assertSame('CONCEPTUAL', $legal['depiction_mode']);
        $this->assertStringContainsString('no office', strtolower((string) $legal['allowed_objects'][0]));
    }
}
