<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocationDisplayTruthService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ReviewsLocationDisplayTruthStep25C11Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        LocationDisplayTruthService::forget();
    }

    public function test_conflicting_stored_city_is_not_displayed_and_verified_area_is_used(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();

        // Mirrors the QA location "Berăria Veche": stored city Miami, verified
        // profile address in Iași.
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
            'city' => 'Miami',
            'state' => 'IS',
            'postal_code' => '700452',
            'country' => 'RO',
            'formatted_address' => 'Strada Sărărie 212, 700452 Iași, Romania',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => 'Berăria Veche',
            'address' => 'Strada Sărărie 212, 700452 Iași',
            'synced_at' => now(),
        ]);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'A review from the conflicting-geography location.',
            'rating' => 5,
        ]);

        LocationDisplayTruthService::forget();
        $display = app(LocationDisplayTruthService::class)->display($location->refresh());

        $this->assertSame('Iași 700452', $display['locality']);
        $this->assertSame('Berăria Veche', $display['name']);
        $this->assertSame('Strada Sărărie 212, 700452 Iași', $display['address']);
        $this->assertTrue($display['conflicting']);
        $this->assertSame(LocationDisplayTruthService::SOURCE_VERIFIED_PROFILE_CONFLICT, $display['source']);
        $this->assertSame('Iași 700452', ReviewManagementLocationColumn::locality($location));

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertSee('Berăria Veche')
            ->assertSee('Iași 700452')
            ->assertDontSee('Miami');

        // The tooltip on the location column uses the verified address.
        $this->assertSame('Strada Sărărie 212, 700452 Iași', ReviewResource::locationTooltip($location));

        Http::assertNothingSent();
    }

    public function test_location_without_verified_profile_keeps_customer_maintained_area(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Unverified Office',
            'city' => 'Cluj-Napoca',
            'postal_code' => '400001',
            'country' => 'RO',
            'formatted_address' => 'Strada Memorandumului 1, 400001 Cluj-Napoca, Romania',
        ]);

        LocationDisplayTruthService::forget();
        $display = app(LocationDisplayTruthService::class)->display($location);

        $this->assertSame('Cluj-Napoca 400001', $display['locality']);
        $this->assertSame(LocationDisplayTruthService::SOURCE_STORED, $display['source']);
        $this->assertFalse($display['conflicting']);
    }

    public function test_matching_stored_and_verified_geography_is_displayed_from_the_profile_address(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'RoofTop at Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'postal_code' => '07302',
            'country' => 'US',
            'formatted_address' => '1st St #1, Jersey City, NJ 07302, USA',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => 'RoofTop at Exchange Place',
            'address' => '1 Exchange Pl, Jersey City, NJ 07302',
            'synced_at' => now(),
        ]);

        LocationDisplayTruthService::forget();
        $display = app(LocationDisplayTruthService::class)->display($location->refresh());

        $this->assertSame('Jersey City 07302', $display['locality']);
        $this->assertSame(LocationDisplayTruthService::SOURCE_VERIFIED_PROFILE, $display['source']);
        $this->assertFalse($display['conflicting']);
    }

    public function test_verified_profile_without_address_does_not_change_the_display(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Addressless Office',
            'city' => 'Brașov',
            'postal_code' => '500001',
            'country' => 'RO',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => 'Addressless Office',
            'address' => '',
            'synced_at' => now(),
        ]);

        LocationDisplayTruthService::forget();
        $display = app(LocationDisplayTruthService::class)->display($location->refresh());

        $this->assertSame('Brașov 500001', $display['locality']);
        $this->assertSame(LocationDisplayTruthService::SOURCE_STORED, $display['source']);
    }

    public function test_postal_code_extraction_uses_the_last_verified_numeric_token(): void
    {
        $this->assertSame('10001', LocationDisplayTruthService::postalCodeFromAddress('1150 Broadway Entrance, New York, NY 10001'));
        $this->assertSame('07302', LocationDisplayTruthService::postalCodeFromAddress('1 Exchange Pl, Jersey City, NJ 07302'));
        $this->assertSame('700452', LocationDisplayTruthService::postalCodeFromAddress('Strada Sărărie 212, 700452 Iași'));
        $this->assertNull(LocationDisplayTruthService::postalCodeFromAddress('Bulevardul Dacia, Iași'));
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
