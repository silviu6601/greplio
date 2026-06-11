<?php

namespace Tests\Feature;

class GreplioLocationBasedPricingDocsTest extends FeatureTest
{
    public function test_pricing_doc_exists_and_documents_location_based_tiers(): void
    {
        $path = base_path('docs/greplio-location-based-pricing.md');

        $this->assertFileExists($path);

        $doc = file_get_contents($path);

        foreach ([
            'Starter: up to 5 locations, $1,500/month',
            'Growth: up to 15 locations, $2,500/month',
            'Scale: up to 30 locations, $4,000/month',
            'Enterprise: 30+ locations, custom',
            'Billing is based on monitored locations, not users',
            'Users/team members do not increase subscription price',
            '$750 base + $75-$100 per location/month',
            'max_locations=5',
            'max_locations=15',
            'max_locations=30',
            'SaaSykit seat-based billing is intentionally not used',
            'Lemon Squeezy',
        ] as $expected) {
            $this->assertStringContainsString($expected, $doc);
        }
    }
}
