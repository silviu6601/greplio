<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Filament\Dashboard\Resources\Locations\Pages\EditLocation;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\ExternalLocationIdentitiesRelationManager;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\LocationOnboardingService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

class LocationOnboardingServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config()->set('services.greplio.location_billing_default_max_locations', 100);
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_creates_location_and_external_identity_from_selected_place_payload(): void
    {
        $tenant = $this->createTenant();

        $location = app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload());

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->first();

        $this->assertSame($tenant->id, $location->tenant_id);
        $this->assertSame('Greplio Coffee Downtown', $location->name);
        $this->assertSame('100 Main St, Austin, TX 78701, USA', $location->formatted_address);
        $this->assertSame('+1 512-555-0100', $location->phone);
        $this->assertSame('https://www.greplio.example/downtown', $location->website_url);
        $this->assertSame(30.2672, $location->latitude);
        $this->assertSame(-97.7431, $location->longitude);
        $this->assertSame('https://maps.google.com/?cid=1234567890', $location->google_maps_url);
        $this->assertSame('100 Main St', $location->address_line_1);
        $this->assertSame('Austin', $location->city);
        $this->assertSame('TX', $location->state);
        $this->assertSame('78701', $location->postal_code);
        $this->assertSame('US', $location->country);
        $this->assertIsArray($location->address_components);
        $this->assertNotNull($identity);
        $this->assertSame('place_id', $identity->external_id_type);
        $this->assertSame('ChIJGreplioPlace123', $identity->external_id_value);
        $this->assertSame('ChIJGreplioPlace123', $identity->place_id);
        $this->assertSame('ChIJGreplioPlace123', $identity->provider_location_id);
        $this->assertSame('1234567890', $identity->cid);
        $this->assertSame('google_places_autocomplete', $identity->metadata['source']);
        $this->assertSame('1234567890', $identity->metadata['cid']);
        $this->assertSame('https://maps.google.com/?cid=1234567890', $identity->metadata['google_maps_url']);
        $this->assertSame('Greplio Coffee Downtown', $identity->metadata['raw_safe_place_payload']['name']);
        $this->assertArrayNotHasKey('api_key', $identity->metadata['raw_safe_place_payload']);
    }

    public function test_first_google_location_applies_reply_style_industry_and_ai_draft_defaults(): void
    {
        $tenant = $this->createTenant();

        app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
            'primaryType' => 'restaurant',
            'types' => ['restaurant', 'food', 'establishment'],
        ]));

        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $replyStyle = BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $aiDraftRules = AiReplySetting::query()->where('tenant_id', $tenant->id)->whereNull('location_id')->firstOrFail();

        $this->assertSame(IndustryBusinessType::RESTAURANT, $industry->industry);
        $this->assertSame('suggested_from_first_location', $industry->metadata['source']);
        $this->assertSame('restaurant', $industry->metadata['detected_google_category']);
        $this->assertSame($industry->default_brand_voice_tone, $replyStyle->tone);
        $this->assertStringContainsString('Do not incentivize positive reviews.', $replyStyle->compliance_notes);
        $this->assertFalse($aiDraftRules->enabled);
        $this->assertSame(AiReplySetting::APPROVAL_ALWAYS_REVIEW, $aiDraftRules->approval_mode);
        Http::assertNothingSent();
    }

    public function test_second_google_location_does_not_overwrite_reply_style_or_ai_draft_rules(): void
    {
        $tenant = $this->createTenant();
        $service = app(LocationOnboardingService::class);

        $service->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
            'primaryType' => 'restaurant',
            'types' => ['restaurant', 'food', 'establishment'],
        ]));

        $replyStyle = BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $replyStyle->update([
            'tone' => BrandVoiceTone::LUXURY,
            'compliance_notes' => 'Custom compliance notes stay in place.',
            'default_apology_style' => 'Custom apology style.',
        ]);
        $aiDraftRules = AiReplySetting::query()->where('tenant_id', $tenant->id)->whereNull('location_id')->firstOrFail();
        $aiDraftRules->update([
            'enabled' => true,
            'approval_mode' => AiReplySetting::APPROVAL_HIGH_RISK_ONLY,
            'allow_ai_for_high_risk' => false,
        ]);

        $service->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
            'place_id' => 'ChIJGreplioPlace456',
            'name' => 'Greplio Dental Uptown',
            'primaryType' => 'dentist',
            'types' => ['dentist', 'health', 'establishment'],
        ]));

        $this->assertSame(2, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(IndustryBusinessType::RESTAURANT, IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->firstOrFail()->industry);
        $this->assertSame(BrandVoiceTone::LUXURY, $replyStyle->refresh()->tone);
        $this->assertSame('Custom compliance notes stay in place.', $replyStyle->compliance_notes);
        $this->assertSame('Custom apology style.', $replyStyle->default_apology_style);
        $this->assertTrue($aiDraftRules->refresh()->enabled);
        $this->assertSame(AiReplySetting::APPROVAL_HIGH_RISK_ONLY, $aiDraftRules->approval_mode);
        $this->assertFalse($aiDraftRules->allow_ai_for_high_risk);
        $this->assertSame(1, AiReplySetting::query()->where('tenant_id', $tenant->id)->whereNull('location_id')->count());
        Http::assertNothingSent();
    }

    public function test_onboarding_without_cid_stores_place_id_only(): void
    {
        $tenant = $this->createTenant();

        $location = app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
            'url' => 'https://maps.google.com/?q=place_id:ChIJGreplioPlace123',
        ]));

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->firstOrFail();

        $this->assertSame('ChIJGreplioPlace123', $identity->place_id);
        $this->assertNull($identity->cid);
        $this->assertNull($identity->metadata['cid']);
    }

    public function test_google_action_creates_location_and_identity_from_selected_place_payload(): void
    {
        config()->set('services.google.maps_browser_key', 'browser-key-for-test');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(AddLocationFromGoogle::class)
            ->set('google_place_search', 'Greplio Coffee Downtown')
            ->set('place_id', 'ChIJGreplioPlace123')
            ->set('name', 'Greplio Coffee Downtown')
            ->set('formatted_address', '100 Main St, Austin, TX 78701, USA')
            ->set('phone', '+1 512-555-0100')
            ->set('website', 'https://www.greplio.example/downtown')
            ->set('latitude', 30.2672)
            ->set('longitude', -97.7431)
            ->set('google_maps_url', 'https://maps.google.com/?cid=1234567890')
            ->set('address_components_json', json_encode($this->googlePlacePayload()['address_components']))
            ->set('raw_place_payload_json', json_encode($this->googlePlacePayload()))
            ->set('update_existing', false)
            ->call('save');

        $location = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'Greplio Coffee Downtown')
            ->firstOrFail();

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->firstOrFail();

        $this->assertSame('ChIJGreplioPlace123', $identity->place_id);
        $this->assertSame('1234567890', $identity->cid);
        $this->assertSame('100 Main St, Austin, TX 78701, USA', $location->formatted_address);
        $this->assertSame('google_places_autocomplete', $identity->metadata['source']);

        Http::assertNothingSent();
    }

    public function test_duplicate_place_id_is_handled_safely(): void
    {
        $tenant = $this->createTenant();
        $service = app(LocationOnboardingService::class);
        $location = $service->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload());

        try {
            $service->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
                'name' => 'Duplicate Name',
            ]));
            $this->fail('Expected duplicate place ID validation exception was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('place_id', $exception->errors());
        }

        $updatedLocation = $service->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload([
            'name' => 'Greplio Coffee Updated',
            'formatted_phone_number' => '+1 512-555-0199',
        ]), updateExisting: true);

        $this->assertSame($location->id, $updatedLocation->id);
        $this->assertSame('Greplio Coffee Updated', $updatedLocation->name);
        $this->assertSame('+1 512-555-0199', $updatedLocation->phone);
        $this->assertSame(1, ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('provider_slug', 'google')
            ->where('external_id_value', 'ChIJGreplioPlace123')
            ->count());
    }

    public function test_tenant_isolation_is_preserved(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $service = app(LocationOnboardingService::class);

        $tenantALocation = $service->createOrUpdateFromGooglePlace($tenantA, $this->googlePlacePayload());
        $tenantBLocation = $service->createOrUpdateFromGooglePlace($tenantB, $this->googlePlacePayload());

        $this->assertNotSame($tenantALocation->id, $tenantBLocation->id);
        $this->assertSame(1, ExternalLocationIdentity::query()->where('tenant_id', $tenantA->id)->where('place_id', 'ChIJGreplioPlace123')->count());
        $this->assertSame(1, ExternalLocationIdentity::query()->where('tenant_id', $tenantB->id)->where('place_id', 'ChIJGreplioPlace123')->count());

        $this->expectException(AuthorizationException::class);

        $service->createOrUpdateFromGooglePlace($tenantA, $this->googlePlacePayload([
            'place_id' => 'ChIJGreplioPlace999',
        ]), $tenantBLocation);
    }

    public function test_backfill_google_cids_repairs_missing_identity_cid_from_location_maps_url(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'google_maps_url' => 'https://maps.google.com/?cid=2758874712241637663',
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
            'google_maps_url' => 'https://maps.google.com/?cid=9999999999999999999',
        ]);
        $identityA = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJTenantAPlace',
            'cid' => null,
            'metadata' => [],
        ]);
        $identityB = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationB->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJTenantBPlace',
            'cid' => null,
            'metadata' => [],
        ]);

        $counts = app(GoogleMapsCidService::class)->backfillMissingIdentityCids($tenantA->id);

        $this->assertSame(1, $counts['locations_checked']);
        $this->assertSame(1, $counts['identities_updated']);
        $this->assertSame('2758874712241637663', $identityA->refresh()->cid);
        $this->assertSame('2758874712241637663', $identityA->metadata['cid']);
        $this->assertNull($identityB->refresh()->cid);
    }

    public function test_backfill_google_cids_command_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
            'google_maps_url' => 'https://maps.google.com/?cid=2758874712241637663',
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
            'google_maps_url' => 'https://maps.google.com/?cid=9999999999999999999',
        ]);
        $identityA = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'provider_slug' => 'google',
            'cid' => null,
            'metadata' => [],
        ]);
        $identityB = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationB->id,
            'provider_slug' => 'google',
            'cid' => null,
            'metadata' => [],
        ]);

        $this->artisan('greplio:backfill-google-cids', [
            '--tenant-id' => $tenantA->id,
        ])
            ->assertSuccessful()
            ->expectsOutput('Checked 1 locations and updated 1 Google profile IDs.');

        $this->assertSame('2758874712241637663', $identityA->refresh()->cid);
        $this->assertNull($identityB->refresh()->cid);
    }

    public function test_missing_place_id_is_rejected(): void
    {
        try {
            app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($this->createTenant(), $this->googlePlacePayload([
                'place_id' => null,
            ]));
            $this->fail('Expected missing place ID validation exception was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Choose a Google result from the list before saving, or use Add manually.',
                $exception->errors()['place_id'][0],
            );
        }
    }

    public function test_google_action_missing_place_id_fails_with_friendly_validation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(AddLocationFromGoogle::class)
            ->set('name', 'Manual Business Without Place')
            ->set('formatted_address', '100 Main St, Austin, TX 78701, USA')
            ->set('update_existing', false)
            ->call('save')
            ->assertHasErrors(['place_id']);

        $this->assertSame(0, Location::query()->where('tenant_id', $tenant->id)->count());

        Http::assertNothingSent();
    }

    public function test_no_real_google_api_call_is_made(): void
    {
        $tenant = $this->createTenant();

        app(LocationOnboardingService::class)->createOrUpdateFromGooglePlace($tenant, $this->googlePlacePayload());

        Http::assertNothingSent();
    }

    public function test_location_resource_google_action_is_accessible_to_permitted_user(): void
    {
        config()->set('services.google.maps_browser_key', 'browser-key-for-test');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Add Location')
            ->assertDontSee('GOOGLE_PLACES_API_KEY');

        $this->get(LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('place-search')
            ->assertSee('browser-key-for-test')
            ->assertDontSee('GOOGLE_PLACES_API_KEY');
    }

    public function test_google_profile_ids_ui_exposes_cid_separately_from_place_id(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
            'cid' => '2758874712241637663',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ExternalLocationIdentitiesRelationManager::class, [
            'ownerRecord' => $location,
            'pageClass' => EditLocation::class,
        ])
            ->assertSee('CID')
            ->assertSee('Place ID')
            ->assertSee('2758874712241637663')
            ->assertSee('ChIJ1YtnRfxZwokRH4n4Au99SSY');
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function googlePlacePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'place_id' => 'ChIJGreplioPlace123',
            'name' => 'Greplio Coffee Downtown',
            'formatted_address' => '100 Main St, Austin, TX 78701, USA',
            'formatted_phone_number' => '+1 512-555-0100',
            'website' => 'https://www.greplio.example/downtown',
            'geometry' => [
                'location' => [
                    'lat' => 30.2672,
                    'lng' => -97.7431,
                ],
            ],
            'url' => 'https://maps.google.com/?cid=1234567890',
            'api_key' => 'should-not-be-stored',
            'address_components' => [
                [
                    'long_name' => '100',
                    'short_name' => '100',
                    'types' => ['street_number'],
                ],
                [
                    'long_name' => 'Main St',
                    'short_name' => 'Main St',
                    'types' => ['route'],
                ],
                [
                    'long_name' => 'Austin',
                    'short_name' => 'Austin',
                    'types' => ['locality'],
                ],
                [
                    'long_name' => 'Texas',
                    'short_name' => 'TX',
                    'types' => ['administrative_area_level_1'],
                ],
                [
                    'long_name' => '78701',
                    'short_name' => '78701',
                    'types' => ['postal_code'],
                ],
                [
                    'long_name' => 'United States',
                    'short_name' => 'US',
                    'types' => ['country'],
                ],
            ],
        ], $overrides);
    }
}
