<?php

namespace Tests\Unit;

use App\Models\BusinessTwinVersion;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\BusinessTwin\BusinessCategoryResolver;
use App\Services\BusinessTwin\BusinessMarketResolver;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InternationalCategoryResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_key_prefers_a_canonical_google_identity(): void
    {
        $service = app(SearchIntelligenceService::class);
        $method = new \ReflectionMethod($service, 'categoryKey');
        $method->setAccessible(true);

        $this->assertSame('categories/gcid:dental_clinic', $method->invoke($service, [
            'primary_category' => ['name' => 'categories/gcid:dental_clinic'],
        ]));
    }

    public function test_category_key_never_matches_labels_by_substring(): void
    {
        $service = app(SearchIntelligenceService::class);
        $method = new \ReflectionMethod($service, 'categoryKey');
        $method->setAccessible(true);

        // "Dental" resembles "dental clinic" but is not the same category identity.
        $this->assertSame('dental', $method->invoke($service, ['category' => 'Dental']));
        $this->assertSame('dental clinic', $method->invoke($service, ['category' => 'Dental clinic']));
    }

    public function test_seed_terms_use_the_official_localized_label_and_never_fall_back_to_english(): void
    {
        $service = app(SearchIntelligenceService::class);
        $business = [
            'category' => 'Dental clinic',
            'services' => [],
            'canonical' => [
                'primary' => [
                    'canonical_id' => 'categories/gcid:dental_clinic',
                    'original_label' => 'Dental clinic',
                    'localized_label' => 'Cabinet stomatologic',
                ],
            ],
        ];

        $seeds = $service->seedTerms($business, 'ro');

        $this->assertSame('cabinet stomatologic', mb_strtolower($seeds[0]));
        $this->assertNotContains('dental clinic', $seeds);
    }

    public function test_seed_terms_for_an_unsupported_language_do_not_use_english_hints(): void
    {
        $service = app(SearchIntelligenceService::class);
        $business = [
            'category' => 'Dental clinic',
            'services' => ['Implant dentar'],
        ];

        $seeds = $service->seedTerms($business, 'xx');

        // No dictionary entry for `xx`, so only the provider label and services remain.
        $this->assertSame(['Dental clinic', 'implant dentar'], $seeds);
        $this->assertContains('implant dentar', $seeds);
    }

    public function test_required_romanian_and_english_phrases_classify_from_context_not_hardcoding(): void
    {
        $service = app(SearchIntelligenceService::class);
        $business = ['category' => 'Dental clinic', 'services' => ['Detartraj', 'Implant dentar']];

        $this->assertSame([
            'cabinet stomatologic',
            'clinica stomatologica',
            'clinica dentara',
            'dentist',
            'stomatolog',
            'medic stomatolog',
            'detartraj',
            'implant dentar',
        ], $service->seedTerms($business, 'ro'));
    }

    #[DataProvider('industryFixtures')]
    public function test_seed_terms_generalize_beyond_the_romanian_dental_clinic(
        string $category,
        string $language,
        array $expectedFirstSeed,
    ): void {
        $service = app(SearchIntelligenceService::class);
        $seeds = $service->seedTerms(['category' => $category, 'services' => []], $language);

        $this->assertNotEmpty($seeds);
        $this->assertSame($expectedFirstSeed, $seeds);
    }

    public static function industryFixtures(): array
    {
        return [
            'romanian car repair' => ['auto repair shop', 'ro', ['service auto']],
            'romanian beauty salon' => ['beauty salon', 'ro', ['salon de infrumusetare']],
            'german plumbing' => ['plumber', 'de', ['klempner', 'installateur']],
            'french restaurant' => ['restaurant', 'fr', ['restaurant']],
            'spanish dental clinic' => ['dentist', 'es', ['dentista']],
            'us plumbing uses the provider label without english dictionary' => ['Plumber', 'en', ['Plumber']],
            'industry absent from the legacy dictionary' => ['Tire shop', 'en', ['Tire shop']],
            'unresolved language keeps the provider label' => ['Restaurant', 'xx', ['Restaurant']],
        ];
    }

    public function test_market_resolver_prefers_the_owner_language_and_never_assumes_us(): void
    {
        $location = Location::factory()->create([
            'search_language' => 'ro',
            'google_connection_status' => 'not_connected',
        ]);

        $market = app(BusinessMarketResolver::class)->resolve($location);

        $this->assertSame('ro', $market['language']);
        $this->assertSame('owner_preference', $market['source']);
        $this->assertSame('high', $market['confidence']);
        $this->assertNotSame('United States', $market['country']);
    }

    public function test_market_resolver_reads_connected_region_locality_and_language(): void
    {
        $location = Location::factory()->create(['google_connection_status' => 'connected', 'google_location_id' => 'locations/1']);
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'address' => ['locality' => 'Iasi', 'regionCode' => 'RO', 'languageCode' => 'ro'],
            ],
        ]);

        $market = app(BusinessMarketResolver::class)->resolve($location);

        $this->assertSame('RO', $market['country_code']);
        $this->assertSame('Romania', $market['country']);
        $this->assertSame('Iasi', $market['locality']);
        $this->assertSame('ro', $market['language']);
    }

    public function test_market_resolver_supports_a_multilingual_canadian_business(): void
    {
        $location = Location::factory()->create([
            'google_connection_status' => 'not_connected',
            'search_language' => 'fr',
            'secondary_search_languages' => ['en'],
        ]);

        $market = app(BusinessMarketResolver::class)->resolve($location);

        $this->assertSame('fr', $market['language']);
        $this->assertSame(['en'], $market['secondary_languages']);
    }

    public function test_market_resolver_reports_an_unresolved_country_without_a_us_fallback(): void
    {
        $location = Location::factory()->create([
            'google_connection_status' => 'connected',
            'google_location_id' => 'locations/1',
        ]);
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['address' => ['locality' => 'Kyiv', 'regionCode' => 'UA']],
        ]);

        $market = app(BusinessMarketResolver::class)->resolve($location);

        $this->assertSame('UA', $market['country_code']);
        $this->assertNull($market['language']);
        $this->assertNotSame('United States', $market['country']);
        $this->assertSame('medium', $market['confidence']);
    }

    #[DataProvider('localizedMarketFixtures')]
    public function test_category_labels_resolve_for_the_business_country_not_the_dashboard_language(
        string $region,
        string $expectedLanguage,
    ): void {
        $location = Location::factory()->create([
            'search_language' => null,
            'google_connection_status' => 'connected',
            'google_location_id' => 'locations/1',
        ]);
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'address' => ['regionCode' => $region, 'languageCode' => $expectedLanguage],
            ],
        ]);

        $market = app(BusinessMarketResolver::class)->resolve($location);

        $this->assertSame($region, $market['country_code']);
        $this->assertSame($expectedLanguage, $market['language']);
        $this->assertSame('connected_profile', $market['source']);
    }

    public static function localizedMarketFixtures(): array
    {
        return [
            'Romanian clinic' => ['RO', 'ro'],
            'US business' => ['US', 'en'],
            'German business' => ['DE', 'de'],
            'Spanish business' => ['ES', 'es'],
        ];
    }

    public function test_category_resolver_keeps_identity_and_label_separate_without_network(): void
    {
        $location = Location::factory()->create([
            'bundle_team_id' => null,
            'google_connection_status' => 'connected',
            'google_location_id' => 'locations/1',
        ]);
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'primary_category' => ['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic'],
                'secondary_categories' => [],
            ],
        ]);

        $resolved = app(BusinessCategoryResolver::class)->resolve($location);

        $this->assertSame('categories/gcid:dental_clinic', $resolved['primary']['canonical_id']);
        $this->assertSame('Dental clinic', $resolved['primary']['original_label']);
        $this->assertNull($resolved['primary']['localized_label'] ?? null);
        $this->assertSame(BusinessCategoryResolver::STATUS_ID_ONLY, $resolved['primary']['resolution']);
    }

    public function test_category_resolver_marks_label_only_data_honestly(): void
    {
        $location = Location::factory()->create(['google_connection_status' => 'not_connected']);
        BusinessTwinVersion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'version' => 1,
            'identity' => ['place_id' => 'ChIJ...'],
            'public_profile' => ['categories' => ['primary' => 'Dental clinic', 'additional' => null, 'category_ids' => null]],
            'profile_observed_at' => now(),
        ]);

        $resolved = app(BusinessCategoryResolver::class)->resolve($location);

        $this->assertSame('Dental clinic', $resolved['primary']['original_label']);
        $this->assertSame('', $resolved['primary']['canonical_id']);
        $this->assertSame(BusinessCategoryResolver::STATUS_LABEL_ONLY, $resolved['primary']['resolution']);
    }

    public function test_category_identity_normalizes_across_provider_formats(): void
    {
        $method = new \ReflectionMethod(BusinessCategoryResolver::class, 'canonicalId');
        $method->setAccessible(true);
        $resolver = app(BusinessCategoryResolver::class);

        $this->assertSame('categories/gcid:dental_clinic', $method->invoke($resolver, 'categories/gcid:dental_clinic'));
        $this->assertSame('categories/gcid:dental_clinic', $method->invoke($resolver, 'gcid:dental_clinic'));
        $this->assertSame('categories/gcid:dental_clinic', $method->invoke($resolver, 'categories/gcid:dental_clinic '));
        // Numeric DataForSEO category ids are a different format and never compare equal to gcid.
        $this->assertSame('1016', $method->invoke($resolver, '1016'));
    }

    public function test_the_primary_category_is_not_repeated_among_additional_categories(): void
    {
        $location = Location::factory()->create([
            'bundle_team_id' => null,
            'google_connection_status' => 'connected',
            'google_location_id' => 'locations/1',
        ]);
        ProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'primary_category' => ['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic'],
                'secondary_categories' => [
                    ['name' => 'gcid:dental_clinic', 'displayName' => 'Dental clinic'],
                    ['name' => 'categories/gcid:dental_surgeon', 'displayName' => 'Dental surgeon'],
                ],
            ],
        ]);

        $resolved = app(BusinessCategoryResolver::class)->resolve($location);

        $this->assertSame(['categories/gcid:dental_surgeon'], array_column($resolved['additional'], 'canonical_id'));
    }
}
