<?php

namespace Tests\Feature;

use App\Services\ContinuousIntelligence\KeywordSeedDiscovery;

class KeywordSeedDiscoveryTest extends FeatureTest
{
    public function test_seeds_are_extracted_from_every_evidence_source_with_their_confirmation_state(): void
    {
        $observation = [
            'business' => ['categories' => ['Dental clinic', 'Orthodontist']],
            'listed_services' => ['Teeth whitening'],
            'owner' => ['offered_services' => ['Dental implants']],
            'website_services' => [['name' => 'Invisalign'], ['name' => 'Children dentistry']],
            'google_terms' => [
                ['searchKeyword' => 'dental clinic', 'value' => null],
                ['searchKeyword' => 'stomatologie', 'value' => 42],
            ],
            'demand' => [['keyword' => 'dentist', 'volume' => 100]],
            'discovered' => [['keyword' => 'teeth cleaning', 'confirmed' => false]],
        ];

        $seeds = collect(app(KeywordSeedDiscovery::class)->seeds($observation))->keyBy('keyword');

        $this->assertSame('dental clinic', $seeds->get('dental clinic')['keyword']);
        $this->assertFalse($seeds->get('dental clinic')['confirmed']);
        $this->assertSame('category', $seeds->get('dental clinic')['source']);

        $this->assertSame('teeth whitening', $seeds->get('teeth whitening')['keyword']);
        $this->assertTrue($seeds->get('teeth whitening')['confirmed']);
        $this->assertSame('listed_service', $seeds->get('teeth whitening')['source']);

        $this->assertTrue($seeds->get('dental implants')['confirmed']);
        $this->assertSame('owner_confirmed', $seeds->get('dental implants')['source']);

        $this->assertFalse($seeds->get('invisalign')['confirmed']);
        $this->assertSame('website', $seeds->get('invisalign')['source']);

        $this->assertSame('google_terms', $seeds->get('stomatologie')['source']);
        $this->assertFalse($seeds->get('dentist')['confirmed']);
        $this->assertSame('prior_demand', $seeds->get('dentist')['source']);
    }

    public function test_confirmed_seeds_are_only_google_or_owner_confirmed_offerings(): void
    {
        $observation = [
            'business' => ['categories' => ['Plumber']],
            'listed_services' => ['Drain cleaning'],
            'owner' => ['offered_services' => ['Water heater installation']],
            'website_services' => [['name' => 'Sump pump repair']],
            'google_terms' => ['burst pipe repair'],
            'demand' => [],
            'discovered' => [],
        ];

        $confirmed = app(KeywordSeedDiscovery::class)->confirmedSeeds($observation);

        $this->assertSame(
            ['drain cleaning', 'water heater installation'],
            array_column($confirmed, 'keyword'),
        );
    }
}
