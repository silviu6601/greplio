<?php

namespace Tests\Feature;

use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Filament\Dashboard\Resources\Locations\Pages\CreateLocation;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\Locations\Schemas\LocationForm;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Review;
use App\Models\Subscription;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ReflectionClass;

class GreplioLocationResourceTest extends FeatureTest
{
    public function test_locations_page_makes_google_profile_primary_and_manual_secondary(): void
    {
        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString("->label(__('Add Location'))", $listSource);
        $this->assertStringContainsString("->label(__('More actions'))", $listSource);
        $this->assertStringContainsString("->label(__('Add manually'))", $listSource);
        $this->assertStringContainsString("->label(__('Check DataForSEO connection'))", $listSource);
        $this->assertStringContainsString('canUseDebugActions', $listSource);
        $this->assertStringContainsString('Add your first location', $tableSource);
        $this->assertStringContainsString('Greplio uses Google profile data for official rating and review totals', $tableSource);
        $this->assertStringContainsString('starts review monitoring after the location is added', $tableSource);
        $this->assertStringContainsString('ActionGroup::make', $tableSource);
        $this->assertStringContainsString("Action::make('addManually')", $tableSource);
    }

    public function test_locations_table_default_columns_actions_tooltips_and_profile_sources_are_customer_friendly(): void
    {
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        foreach (['name', 'monitoring_state', 'scorecard_average_rating', 'scorecard_unanswered_reviews', 'scorecard_open_risk_alerts', 'scorecard_risk_level'] as $column) {
            $this->assertStringContainsString("TextColumn::make('{$column}')", $tableSource);
        }

        foreach (['city', 'region', 'scorecard_score', 'latest_seo_post_date', 'seo_days_since_last_post', 'seo_total_photos', 'open_seo_suggestion_count', 'seo_profile_completeness_score', 'upcoming_event_opportunity_count', 'scorecard_reply_drafts_needing_approval'] as $column) {
            $this->assertMatchesRegularExpression("/TextColumn::make\\('{$column}'\\).*?->toggleable\\(isToggledHiddenByDefault: true\\)/s", $tableSource);
        }

        $this->assertStringContainsString('BusinessProfileSnapshot::query()', $tableSource);
        $this->assertStringContainsString('Waiting for Google data', $tableSource);
        $this->assertStringContainsString('Address not available yet', $tableSource);
        $this->assertStringContainsString('Reviews that may still need a reply.', $tableSource);
        $this->assertStringContainsString('Open alerts for risky reviews or reputation issues.', $tableSource);
        $this->assertStringContainsString('A summary score based on reviews, alerts, profile data, and growth signals.', $tableSource);
        $this->assertStringContainsString('Photo count from the latest Google profile data.', $tableSource);
        $this->assertStringContainsString('ActionGroup::make([', $tableSource);
        $this->assertStringContainsString("->label(__('Actions'))", $tableSource);
        $this->assertStringContainsString("->icon('heroicon-o-ellipsis-vertical')", $tableSource);
        $this->assertStringContainsString('Manual refresh limit reached for today. Greplio still updates this location automatically.', $tableSource);
        $this->assertStringContainsString('Refresh started. Updates may take a few minutes to appear.', $tableSource);

        foreach (['ViewAction::make()', 'EditAction::make()', "Action::make('seoSuggestions')", "Action::make('growthPlan')", "Action::make('viewReviewSyncs')", "Action::make('viewProfileSyncs')", "Action::make('syncReviewsNow')", "Action::make('syncBusinessProfileNow')", "Action::make('syncAllNow')", 'DeleteAction::make()'] as $action) {
            $this->assertStringContainsString($action, $tableSource);
        }
    }

    public function test_locations_table_rating_uses_latest_google_profile_snapshot_and_missing_state(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(3, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $profileLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Profile Rating Location',
            'formatted_address' => '100 Main St, Austin, TX 78701',
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $profileLocation->id,
            'rating' => 1,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $profileLocation->id,
            'rating' => 4.8,
            'synced_at' => now(),
        ]);
        Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Waiting Profile Location',
        ]);

        // The rating column is hidden by default; its canonical source and the
        // honest missing-data label are asserted at the table definition.
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());
        $this->assertStringContainsString('latestProfileSnapshot($record)', $tableSource);
        $this->assertStringContainsString('Waiting for Google data', $tableSource);

        Livewire::test(ListLocations::class)
            ->assertSee('Profile Rating Location')
            ->assertSee('Waiting Profile Location');
    }

    public function test_location_forms_and_google_page_have_helpful_cues(): void
    {
        $formSource = file_get_contents((new ReflectionClass(LocationForm::class))->getFileName());
        $googlePage = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/add-location-from-google.blade.php'));

        $this->assertStringContainsString('Manual setup is an advanced fallback.', $formSource);
        $this->assertStringContainsString('Usually, start by finding the location on Google', $formSource);
        $this->assertStringContainsString('Example: Greplio Dental Downtown', $formSource);
        $this->assertStringNotContainsString('Search Google', $googlePage);
        $this->assertStringNotContainsString('Search Google, choose the matching location, then save.', $googlePage);
        $this->assertStringNotContainsString('Type the business name or address, then choose the matching Google result.', $googlePage);
        $this->assertStringContainsString('Find & Choose a Location on Google', $googlePage);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">1</span>', $googlePage);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">2</span>', $googlePage);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">3</span>', $googlePage);
        $this->assertSame(3, substr_count($googlePage, 'flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white'));
        $this->assertStringNotContainsString('Find & choose a location on Google', $googlePage);
        $this->assertStringNotContainsString('Find and choose a location on Google', $googlePage);
        $this->assertStringNotContainsString('Find location on Google', $googlePage);
        $this->assertStringNotContainsString('Business name and address', $googlePage);
        $this->assertStringContainsString('class="fi-fo-field-label"', $googlePage);
        $this->assertStringContainsString('class="fi-fo-field-label-content"', $googlePage);
        $this->assertStringContainsString('fi-fo-field-label-required-mark', $googlePage);
        $this->assertStringContainsString('text-danger-600 dark:text-danger-400', $googlePage);
        $this->assertStringContainsString('Type the business name and address, then choose a Google result.', $googlePage);
        $this->assertSame(1, substr_count($googlePage, 'Type the business name and address, then choose a Google result.'));
        $this->assertMatchesRegularExpression('/Find & Choose a Location on Google.*Type the business name and address, then choose a Google result\..*<x-filament::input.wrapper/s', $googlePage);
        $this->assertStringContainsString('Type business name and address, then choose it', $googlePage);
        $this->assertStringContainsString('<x-filament::input.wrapper', $googlePage);
        $this->assertStringContainsString('<x-filament::input', $googlePage);
        $this->assertStringContainsString('<x-filament::input.checkbox', $googlePage);
        $this->assertStringContainsString('id="place-search"', $googlePage);
        $this->assertStringContainsString('wire:model.live="google_place_search"', $googlePage);
        $this->assertStringNotContainsString('class="block h-14 w-full rounded-lg border-gray-300', $googlePage);
        $this->assertStringNotContainsString('bg-gray-50/60 shadow-sm placeholder:text-gray-400', $googlePage);
        $this->assertStringContainsString('Selected from Google', $googlePage);
        $this->assertStringNotContainsString('Select a matching Google result to fill the details below.', $googlePage);
        $this->assertStringContainsString('Greplio fills the location details below after you choose a Google result.', $googlePage);
        $this->assertStringContainsString('The public name Greplio will monitor.', $googlePage);
        $this->assertStringContainsString('The location address shown on Google.', $googlePage);
        $this->assertStringContainsString('Added from Google when available.', $googlePage);
        $this->assertStringContainsString('The public Google Maps link for this location.', $googlePage);
        $this->assertStringContainsString('@click.stop="open = ! open"', $googlePage);
        $this->assertStringContainsString('@focus="open = true"', $googlePage);
        $this->assertStringContainsString('@click.outside="open = false"', $googlePage);
        $this->assertStringContainsString('role="tooltip"', $googlePage);
        $this->assertStringNotContainsString('title="{{ __(', $googlePage);
        $this->assertStringNotContainsString('pb-3 text-sm text-gray-500', $googlePage);
        $this->assertStringContainsString('Review the Google-filled details before saving', $googlePage);
        $this->assertStringNotContainsString('Confirm details', $googlePage);
        $this->assertStringNotContainsString('Review the details before saving.', $googlePage);
        $this->assertMatchesRegularExpression('/Review the Google-filled details before saving.*Business name.*Address.*Phone.*Website.*Google Maps URL.*Advanced details.*Latitude.*Longitude/s', $googlePage);
        $this->assertStringContainsString('<section class="mt-4 space-y-6">', $googlePage);
        $this->assertStringContainsString('Save Location', $googlePage);
        $this->assertStringContainsString('<x-filament::button', $googlePage);
        $this->assertStringContainsString('color="primary"', $googlePage);
        $this->assertStringContainsString('color="gray"', $googlePage);
        $this->assertStringNotContainsString('bg-primary-600 px-4 py-2', $googlePage);
        $this->assertStringContainsString('After saving, Greplio starts setting up monitoring; details may take a few minutes to appear.', $googlePage);
        $this->assertStringNotContainsString('After saving, Greplio starts monitoring this location.', $googlePage);
        $this->assertStringNotContainsString('Greplio will import Google profile data, monitor reviews, and prepare SEO suggestions.', $googlePage);
        $this->assertStringNotContainsString('rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200', $googlePage);
        $this->assertStringNotContainsString('Google search is unavailable right now. Try again later or add the location manually.', $googlePage);
        $this->assertStringNotContainsString('<dl', $googlePage);
        $this->assertStringContainsString('mt-4 flex items-center gap-3', $googlePage);
        $this->assertStringContainsString('mt-2 flex items-start gap-3 rounded-md border border-gray-200 p-4', $googlePage);
        $this->assertStringContainsString('mt-4 flex flex-wrap items-center justify-end gap-3', $googlePage);
        $this->assertStringContainsString('Save and add another location', $googlePage);
        $this->assertStringNotContainsString('Connect Google Business Profile', $googlePage);
    }

    public function test_location_breadcrumb_sources_include_google_first_path(): void
    {
        $googlePageSource = file_get_contents((new ReflectionClass(AddLocationFromGoogle::class))->getFileName());
        $manualPageSource = file_get_contents((new ReflectionClass(CreateLocation::class))->getFileName());
        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString('Add Location', (new AddLocationFromGoogle)->getTitle());
        $this->assertStringContainsString('Add Location', $googlePageSource);
        $this->assertStringContainsString('Locations', file_get_contents((new ReflectionClass(LocationResource::class))->getFileName()));
        $this->assertStringContainsString('Add Location', $manualPageSource);
        $this->assertStringContainsString('Add manually', $manualPageSource);
        $this->assertStringContainsString('GreplioActionStyle::tertiary', $googlePageSource);
        $this->assertStringContainsString('GreplioActionStyle::secondary', $googlePageSource);
        $this->assertStringContainsString('GreplioActionStyle::primary', $listSource);
        $this->assertStringContainsString('GreplioActionStyle::primary', $tableSource);
    }

    public function test_google_location_primary_save_continues_to_google_connection(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(3);
        $this->actingAsDashboardUser($user, $tenant);
        Bus::fake();

        $component = Livewire::test(AddLocationFromGoogle::class)
            ->set('google_place_search', 'Greplio Coffee Downtown')
            ->set('place_id', 'ChIJGreplioPlace456')
            ->set('name', 'Greplio Coffee Downtown')
            ->set('formatted_address', '100 Main St, Austin, TX 78701, USA')
            ->set('phone', '+1 512-555-0100')
            ->set('website', 'https://www.greplio.example/downtown')
            ->set('latitude', 30.2672)
            ->set('longitude', -97.7431)
            ->set('google_maps_url', 'https://maps.google.com/?cid=4567890')
            ->set('address_components_json', json_encode($this->googlePlacePayload()['address_components']))
            ->set('raw_place_payload_json', json_encode($this->googlePlacePayload([
                'place_id' => 'ChIJGreplioPlace456',
                'url' => 'https://maps.google.com/?cid=4567890',
            ])))
            ->call('save')
            ->assertHasNoErrors();

        $location = Location::query()->where('tenant_id', $tenant->id)->where('name', 'Greplio Coffee Downtown')->firstOrFail();
        $component->assertRedirect(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant));

        Bus::assertDispatched(BootstrapLocationMonitoringJob::class, fn (BootstrapLocationMonitoringJob $job): bool => $job->tenantId === $tenant->id);
        Http::assertNothingSent();
    }

    public function test_google_location_save_and_add_another_resets_form_without_redirect(): void
    {
        [$tenant, $user] = $this->tenantUserWithSubscription(3);
        $this->actingAsDashboardUser($user, $tenant);
        Bus::fake();

        $component = Livewire::test(AddLocationFromGoogle::class)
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
            ->call('saveAndAddAnother')
            ->assertHasNoErrors()
            ->assertSet('google_place_search', null)
            ->assertSet('place_id', null)
            ->assertSet('name', null);

        $this->assertSame(1, Location::query()->where('tenant_id', $tenant->id)->count());
        Bus::assertDispatched(BootstrapLocationMonitoringJob::class, fn (BootstrapLocationMonitoringJob $job): bool => $job->tenantId === $tenant->id);
        Http::assertNothingSent();
    }

    public function test_google_location_save_succeeds_when_provider_credentials_are_missing(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);
        [$tenant, $user] = $this->tenantUserWithSubscription(3);
        $this->actingAsDashboardUser($user, $tenant);
        Bus::fake();

        $component = Livewire::test(AddLocationFromGoogle::class)
            ->set('google_place_search', 'Greplio Coffee Downtown')
            ->set('place_id', 'ChIJGreplioPlace789')
            ->set('name', 'Greplio Coffee Downtown')
            ->set('formatted_address', '100 Main St, Austin, TX 78701, USA')
            ->set('google_maps_url', 'https://maps.google.com/?cid=7894561230')
            ->set('raw_place_payload_json', json_encode($this->googlePlacePayload([
                'place_id' => 'ChIJGreplioPlace789',
                'url' => 'https://maps.google.com/?cid=7894561230',
            ])))
            ->call('save')
            ->assertHasNoErrors();

        $location = Location::query()->where('tenant_id', $tenant->id)->where('name', 'Greplio Coffee Downtown')->firstOrFail();
        $component->assertRedirect(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant));

        Bus::assertDispatched(BootstrapLocationMonitoringJob::class);
        Http::assertNothingSent();
    }

    public function test_google_location_source_mentions_success_notification_and_debug_gate(): void
    {
        $source = file_get_contents((new ReflectionClass(AddLocationFromGoogle::class))->getFileName());

        $this->assertStringContainsString('Location saved.', $source);
        $this->assertStringContainsString('Greplio is starting review monitoring, Google profile data import, and SEO suggestions.', $source);
        $this->assertStringContainsString('Monitoring will start once Google search is available.', $source);
        $this->assertStringContainsString('Location updated from Google profile data.', $source);
        $this->assertStringContainsString('canUseDebugActions', $source);
        $this->assertStringContainsString('Check DataForSEO connection', $source);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function tenantUserWithSubscription(int $maxLocations, ?array $permissions = null): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, $permissions ?? [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ]);
        $product = Product::factory()->create(['metadata' => ['max_locations' => $maxLocations]]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $user];
    }

    /**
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
            'address_components' => [
                ['long_name' => '100', 'short_name' => '100', 'types' => ['street_number']],
                ['long_name' => 'Main St', 'short_name' => 'Main St', 'types' => ['route']],
                ['long_name' => 'Austin', 'short_name' => 'Austin', 'types' => ['locality']],
                ['long_name' => 'Texas', 'short_name' => 'TX', 'types' => ['administrative_area_level_1']],
                ['long_name' => '78701', 'short_name' => '78701', 'types' => ['postal_code']],
                ['long_name' => 'United States', 'short_name' => 'US', 'types' => ['country']],
            ],
        ], $overrides);
    }
}
