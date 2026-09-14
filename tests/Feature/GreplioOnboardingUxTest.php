<?php

namespace Tests\Feature;

use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\AddLocationFromGoogle;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Subscription;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ReflectionClass;

class GreplioOnboardingUxTest extends FeatureTest
{
    public function test_tenant_owner_with_no_locations_sees_start_here_experience(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(3);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(SetupGreplio::class)
            ->assertSee('Set up Greplio')
            ->assertSee('Start with Add Location')
            ->assertSee('Add Location')
            ->assertSee('What you need first')
            ->assertSee('Required')
            ->assertSee('Optional / safe to skip for now')
            ->assertSee('Your plan includes 3 monitored locations. You have used 0.');
    }

    public function test_setup_checklist_uses_google_profile_as_first_action(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(2);
        $this->actingAsDashboardUser($user, $tenant);

        $items = app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user);

        $this->assertSame('google_profile', $items[0]['key']);
        $this->assertSame('Add Location', $items[0]['action_label']);
        $this->assertSame(LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), $items[0]['action_url']);
        $this->assertSame('Add manually', $items[0]['meta']['secondary_action_label']);
    }

    public function test_add_location_customer_copy_uses_single_primary_action(): void
    {
        $page = new AddLocationFromGoogle;
        $pageSource = file_get_contents((new ReflectionClass(AddLocationFromGoogle::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/add-location-from-google.blade.php'));
        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $tableSource = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertSame('Add Location', $page->getTitle());
        $this->assertSame('Add a business location for Greplio to monitor.', $page->getSubheading());
        $this->assertStringContainsString("__('Add Location'),", $pageSource);
        $this->assertStringContainsString("LocationResource::getUrl('index') => __('Locations')", $pageSource);
        $this->assertStringNotContainsString("self::getUrl() => __('Setup Greplio')", $pageSource);
        $this->assertStringContainsString("->label(__('Add Location'))", $listSource);
        $this->assertStringContainsString("->label(__('Add Location'))", $tableSource);
        $this->assertStringNotContainsString('Search Google', $viewSource);
        $this->assertStringNotContainsString("{{ __('Add Location') }}", $viewSource);
        $this->assertStringNotContainsString('Search Google, choose the matching location, then save.', $viewSource);
        $this->assertStringNotContainsString('Type the business name or address, then choose the matching Google result.', $viewSource);
        $this->assertStringContainsString('Find & Choose a Location on Google', $viewSource);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">1</span>', $viewSource);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">2</span>', $viewSource);
        $this->assertStringContainsString('<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white">3</span>', $viewSource);
        $this->assertSame(3, substr_count($viewSource, 'flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs font-semibold text-white'));
        $this->assertStringNotContainsString('Find & choose a location on Google', $viewSource);
        $this->assertStringNotContainsString('Find and choose a location on Google', $viewSource);
        $this->assertStringNotContainsString('Find location on Google', $viewSource);
        $this->assertStringNotContainsString('Business name and address', $viewSource);
        $this->assertStringContainsString('class="fi-fo-field-label"', $viewSource);
        $this->assertStringContainsString('class="fi-fo-field-label-content"', $viewSource);
        $this->assertStringContainsString('fi-fo-field-label-required-mark', $viewSource);
        $this->assertStringContainsString('text-danger-600 dark:text-danger-400', $viewSource);
        $this->assertStringContainsString('Type the business name and address, then choose a Google result.', $viewSource);
        $this->assertSame(1, substr_count($viewSource, 'Type the business name and address, then choose a Google result.'));
        $this->assertMatchesRegularExpression('/Find & Choose a Location on Google.*Type the business name and address, then choose a Google result\..*<x-filament::input.wrapper/s', $viewSource);
        $this->assertStringContainsString('Type business name and address, then choose it', $viewSource);
        $this->assertStringContainsString('<x-filament::input.wrapper', $viewSource);
        $this->assertStringContainsString('<x-filament::input', $viewSource);
        $this->assertStringContainsString('id="place-search"', $viewSource);
        $this->assertStringContainsString('wire:model.live="google_place_search"', $viewSource);
        $this->assertStringContainsString('id="google_place_id" type="hidden" wire:model.live="place_id"', $viewSource);
        $this->assertStringNotContainsString('class="block h-14 w-full rounded-lg border-gray-300', $viewSource);
        $this->assertStringNotContainsString('bg-gray-50/60 shadow-sm placeholder:text-gray-400', $viewSource);
        $this->assertStringContainsString('Review the Google-filled details before saving', $viewSource);
        $this->assertStringNotContainsString('Confirm details', $viewSource);
        $this->assertStringNotContainsString('Review the details before saving.', $viewSource);
        $this->assertStringNotContainsString('Details fill after you select a Google result.', $viewSource);
        $this->assertStringContainsString('Greplio fills the location details below after you choose a Google result.', $viewSource);
        $this->assertStringContainsString('The public name Greplio will monitor.', $viewSource);
        $this->assertStringContainsString('The location address shown on Google.', $viewSource);
        $this->assertStringContainsString('Added from Google when available.', $viewSource);
        $this->assertStringContainsString('The public Google Maps link for this location.', $viewSource);
        $this->assertMatchesRegularExpression('/Review the Google-filled details before saving.*Business name.*Address.*Phone.*Website.*Google Maps URL.*Advanced details.*Latitude.*Longitude/s', $viewSource);
        $this->assertStringContainsString('Save Location', $viewSource);
        $this->assertStringContainsString('<x-filament::button', $viewSource);
        $this->assertStringContainsString('color="primary"', $viewSource);
        $this->assertStringContainsString('color="gray"', $viewSource);
        $this->assertStringNotContainsString('bg-primary-600 px-4 py-2', $viewSource);
        $this->assertStringContainsString('After saving, Greplio starts setting up monitoring; details may take a few minutes to appear.', $viewSource);
        $this->assertStringNotContainsString('After saving, Greplio starts monitoring this location.', $viewSource);
        $this->assertStringNotContainsString('Select a matching Google result to fill the details below.', $viewSource);
        $this->assertStringNotContainsString('pb-3 text-sm text-gray-500', $viewSource);
        $this->assertStringNotContainsString('pb-3 text-sm text-danger', $viewSource);
        $this->assertStringContainsString('x-data="{ open: false }"', $viewSource);
        $this->assertStringContainsString('@click.stop="open = ! open"', $viewSource);
        $this->assertStringContainsString('@focus="open = true"', $viewSource);
        $this->assertStringContainsString('@click.outside="open = false"', $viewSource);
        $this->assertStringContainsString('@keydown.escape.window="open = false"', $viewSource);
        $this->assertStringContainsString('@focusin.window="if (!$el.contains($event.target)) open = false"', $viewSource);
        $this->assertStringContainsString('role="tooltip"', $viewSource);
        $this->assertStringContainsString('pointer-events-none', $viewSource);
        $this->assertStringNotContainsString('title="{{ __(', $viewSource);
        $this->assertStringContainsString('<section class="mt-4 space-y-6">', $viewSource);
        $this->assertStringNotContainsString('Greplio will import Google profile data, monitor reviews, and prepare SEO suggestions.', $viewSource);
        $this->assertStringNotContainsString('rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200', $viewSource);
        $this->assertStringContainsString('Update an existing location if this location is already in Greplio.', $viewSource);
        $this->assertStringContainsString('mt-4 flex items-center gap-3', $viewSource);
        $this->assertStringContainsString('mt-2 flex items-start gap-3 rounded-md border border-gray-200 p-4', $viewSource);
        $this->assertStringContainsString('mt-4 flex flex-wrap items-center justify-end gap-3', $viewSource);
        $this->assertStringNotContainsString('<dl', $viewSource);
        $this->assertStringNotContainsString('SEO checks', $viewSource);
        $this->assertStringNotContainsString('Review monitoring</div>', $viewSource);
        $this->assertStringNotContainsString('Place ID', $viewSource);
        $this->assertStringNotContainsString('Choose a Google suggestion so Greplio can save the real Place ID.', $pageSource.$viewSource);
        $this->assertStringNotContainsString('Add location from Google', $pageSource.$viewSource.$listSource.$tableSource);
        $this->assertStringNotContainsString('Connect Google Business Profile', $pageSource.$viewSource.$listSource.$tableSource);
    }

    public function test_add_location_page_hides_internal_wording_for_normal_customer(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(AddLocationFromGoogle::class)
            ->assertSee('Add Location')
            ->assertDontSee('Search Google')
            ->assertSee('Find & Choose a Location on Google')
            ->assertSee('Type the business name and address, then choose a Google result.')
            ->assertSee('Save Location')
            ->assertDontSee('Google search is unavailable right now. Try again later or add the location manually.')
            ->assertDontSee('Place ID')
            ->assertDontSee('Add location from Google')
            ->assertDontSee('Connect Google Business Profile')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('Business Profile Snapshots')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('provider')
            ->assertDontSee('sync-run');
    }

    public function test_add_location_page_keeps_google_search_states_customer_safe(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/add-location-from-google.blade.php'));

        $this->assertStringContainsString('new window.google.maps.places.Autocomplete', $viewSource);
        $this->assertStringContainsString("autocomplete.addListener('place_changed'", $viewSource);
        $this->assertStringContainsString('unavailableMessage', $viewSource);
        $this->assertStringContainsString('noResultsMessage', $viewSource);
        $this->assertStringContainsString('script.onerror', $viewSource);
        $this->assertStringContainsString('showUnavailableIfUserSearched', $viewSource);
        $this->assertStringContainsString('status(noResultsMessage)', $viewSource);
        $this->assertStringContainsString('No matches found.', $viewSource);
        $this->assertStringContainsString('Try a different name or address, or add manually.', $viewSource);
        $this->assertStringContainsString("setFieldValue('google_place_id', safePayload.place_id)", $viewSource);
        $this->assertStringContainsString("setFieldValue('business-name', safePayload.name)", $viewSource);
        $this->assertStringContainsString("setFieldValue('formatted_address', safePayload.formatted_address)", $viewSource);
        $this->assertStringContainsString("setFieldValue('phone', safePayload.formatted_phone_number)", $viewSource);
        $this->assertStringContainsString("setFieldValue('website', safePayload.website)", $viewSource);
        $this->assertStringContainsString("setFieldValue('google_maps_url', safePayload.url)", $viewSource);
        $this->assertStringNotContainsString('Google search is unavailable right now. Try again later or add the location manually.', $viewSource);
        $this->assertStringNotContainsString('Business Profile Snapshot', $viewSource);
        $this->assertStringNotContainsString('Profile Sync', $viewSource);
        $this->assertStringNotContainsString('DataForSEO', $viewSource);
        $this->assertStringNotContainsString('provider task', $viewSource);
    }

    public function test_add_location_validation_requires_google_result_only_on_save(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(AddLocationFromGoogle::class)
            ->assertDontSee('Choose a Google result from the list before saving, or use Add manually.')
            ->call('save')
            ->assertHasErrors(['place_id'])
            ->assertSee('Choose a Google result from the list before saving, or use Add manually.');

        $this->assertSame(0, Location::query()->where('tenant_id', $tenant->id)->count());
        Http::assertNothingSent();
    }

    public function test_selected_google_result_fills_location_details_and_saves(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);
        Bus::fake();

        Livewire::test(AddLocationFromGoogle::class)
            ->set('google_place_search', 'Greplio Coffee Downtown')
            ->set('place_id', 'ChIJGreplioUxPlace123')
            ->set('name', 'Greplio Coffee Downtown')
            ->set('formatted_address', '100 Main St, Austin, TX 78701, USA')
            ->set('phone', '+1 512-555-0100')
            ->set('website', 'https://www.greplio.example/downtown')
            ->set('latitude', 30.2672)
            ->set('longitude', -97.7431)
            ->set('google_maps_url', 'https://maps.google.com/?cid=1234567890')
            ->set('raw_place_payload_json', json_encode([
                'place_id' => 'ChIJGreplioUxPlace123',
                'name' => 'Greplio Coffee Downtown',
                'formatted_address' => '100 Main St, Austin, TX 78701, USA',
                'formatted_phone_number' => '+1 512-555-0100',
                'website' => 'https://www.greplio.example/downtown',
                'geometry' => ['location' => ['lat' => 30.2672, 'lng' => -97.7431]],
                'url' => 'https://maps.google.com/?cid=1234567890',
                'source' => 'google_places_autocomplete',
            ]))
            ->call('save')
            ->assertHasNoErrors();

        $location = Location::query()->where('tenant_id', $tenant->id)->where('name', 'Greplio Coffee Downtown')->firstOrFail();
        $component->assertRedirect(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: $tenant));

        $identity = ExternalLocationIdentity::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->firstOrFail();

        $this->assertSame('100 Main St, Austin, TX 78701, USA', $location->formatted_address);
        $this->assertSame('+1 512-555-0100', $location->phone);
        $this->assertSame('https://www.greplio.example/downtown', $location->website_url);
        $this->assertSame('ChIJGreplioUxPlace123', $identity->place_id);
        Bus::assertDispatched(BootstrapLocationMonitoringJob::class);
        Http::assertNothingSent();
    }

    public function test_dashboard_and_setup_first_step_share_google_connection_route(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(2);
        $this->actingAsDashboardUser($user, $tenant);

        $setupItems = app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user);
        $dashboard = (new Overview)->dashboardOnboarding();

        $this->assertSame($setupItems[0]['action_url'], $dashboard['next_action_url']);
        $this->assertStringNotContainsString('business-profile-sync-runs', $dashboard['next_action_url']);
    }

    public function test_completion_is_detected_from_existing_tenant_data(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(2);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        $items = collect(app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user))->keyBy('key');

        $this->assertTrue($items['confirm_location']['completed']);
        $this->assertTrue($items['industry_setup']['completed']);
        $this->assertTrue($items['brand_voice']['completed']);
        $this->assertTrue($items['review_request_readiness']['completed']);
    }

    public function test_progress_bar_renders_visible_partial_progress_and_agrees_with_text(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(2);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(SetupGreplio::class)
            ->assertSee('2 of 8 complete')
            ->assertSee('25%')
            ->assertSee('data-setup-progress="25"', false)
            ->assertSee('width: 25%; min-width: 0.5rem', false);
    }

    public function test_dashboard_with_incomplete_setup_shows_compact_start_here_card(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Add Location')
            ->assertSee('0 of 6 complete')
            ->assertSee('Next: Add Location')
            ->assertSee('View setup guide')
            ->assertSee('Create QR assets')
            ->assertSee('Configure requests/team')
            ->assertSee('What needs attention')
            ->assertSee('Recent activity')
            ->assertSee('No action queue yet. Greplio will surface risks after reviews sync.')
            ->assertSee('Recent activity appears after monitoring starts.')
            ->assertSee('Your metrics will appear after your location is added and Google profile data is imported.')
            ->assertSee('Waiting for Google profile data')
            ->assertDontSee('0.00');
    }

    public function test_dashboard_registers_onboarding_first_widgets_without_welcome_card(): void
    {
        $provider = file_get_contents(app_path('Providers/Filament/DashboardPanelProvider.php'));
        $dashboard = file_get_contents(app_path('Filament/Dashboard/Pages/Dashboard.php'));
        $widget = file_get_contents(app_path('Filament/Dashboard/Widgets/GreplioGettingStartedWidget.php'));
        $view = file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-getting-started-widget.blade.php'));

        $this->assertStringNotContainsString('AccountWidget::class', $provider);
        $this->assertStringContainsString('GreplioGettingStartedWidget::class', $dashboard);
        // Step 24A: activation stays first; the mature executive cockpit is
        // registered after it and only renders once setup is complete.
        $this->assertStringContainsString('GreplioDashboardStatusHeroWidget::class', $dashboard);
        $this->assertStringContainsString('GreplioDashboardKpisWidget::class', $dashboard);
        $this->assertStringContainsString('GreplioDashboardWorkWidget::class', $dashboard);
        $this->assertLessThan(strpos($dashboard, 'GreplioDashboardStatusHeroWidget::class'), strpos($dashboard, 'GreplioGettingStartedWidget::class'));
        $this->assertStringContainsString('GreplioGettingStartedWidget::class', $provider);
        $this->assertStringContainsString('GreplioAttentionWidget::class', $provider);
        $this->assertStringContainsString('ReviewOperationsOverviewWidget::class', $provider);
        $this->assertStringContainsString('data-greplio-getting-started-card', $view);
        $this->assertStringContainsString('data-primary-onboarding-cta', $view);
        $this->assertStringContainsString('View setup guide', $view);
        $this->assertStringContainsString('SetupGreplio::getUrl()', $widget);
    }

    public function test_setup_page_includes_how_it_works_numbered_steps_legend_and_subtitles(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(SetupGreplio::class)
            ->assertSee('How Greplio works')
            ->assertSee('Add locations.')
            ->assertSee('Greplio monitors Google reviews and Google profile data.')
            ->assertSee('Official Google rating and total review count come from the latest Google profile data.')
            ->assertSee('You can use QR review assets first, then configure email/SMS review requests later.')
            ->assertSee('Greplio suggests profile and local SEO improvements, but does not post to Google automatically.')
            ->assertSee('Greplio monitors active locations daily by default.')
            ->assertDontSee('Advanced monitoring settings')
            ->assertSee('Step 1: Add Location')
            ->assertSee('Step 5: QR Review Assets')
            ->assertSee('Step 8: View your dashboard')
            ->assertSee('Optional - easy first growth tool')
            ->assertSee('Optional - safe to skip for now')
            ->assertSee('AI replies are drafts and still require human review before publishing.')
            ->assertSee('Complete = ready')
            ->assertSee('Needs setup = action required')
            ->assertSee('Safe to skip = optional for now')
            ->assertSee('Where each area fits')
            ->assertSee('See ratings, risks, tasks, and performance across locations.');
    }

    public function test_page_sources_include_navigation_subtitles_and_guidance_copy(): void
    {
        $expectations = [
            app_path('Filament/Dashboard/Pages/Overview.php') => 'Finish setup to start monitoring reviews, risks, replies, and growth opportunities.',
            app_path('Filament/Dashboard/Pages/SetupGreplio.php') => 'Follow the required and optional steps to start monitoring your first location.',
            app_path('Filament/Dashboard/Resources/Locations/Pages/ListLocations.php') => 'Manage the places Greplio monitors and their Google review links.',
            app_path('Filament/Dashboard/Resources/BusinessProfileSnapshots/Pages/ListBusinessProfileSnapshots.php') => 'View the latest public Google profile data Greplio uses for ratings, review totals, and monitoring status.',
            (new ReflectionClass(BusinessProfileSnapshotResource::class))->getFileName() => 'Google Profile Data',
            (new ReflectionClass(BusinessProfileSyncRunResource::class))->getFileName() => 'Google Profile Data Updates',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/Pages/ListReviewRequestAssets.php') => 'Create QR signs and cards that ask customers for honest feedback.',
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/ListReviewRequestCampaigns.php') => 'Optional and safe to skip while you use QR assets first.',
            app_path('Filament/Dashboard/Resources/ReputationTasks/Pages/ListReputationTasks.php') => 'Assign and track reputation, review, and Google profile tasks for your team.',
            app_path('Filament/Dashboard/Resources/BrandVoiceSettings/Pages/ListBrandVoiceSettings.php') => 'Tell Greplio what kind of business this is, how replies should sound, and when AI draft replies are allowed.',
            app_path('Filament/Dashboard/Resources/IndustryOnboardingSettings/Pages/ListIndustryOnboardingSettings.php') => 'Choose your business type so templates, risks, tasks, and wording fit your industry.',
            app_path('Filament/Dashboard/Resources/AiReplySettings/Pages/ListAiReplySettings.php') => 'Control when Greplio creates AI reply drafts. Drafts are never auto-posted.',
        ];

        foreach ($expectations as $path => $copy) {
            $this->assertStringContainsString($copy, file_get_contents($path));
        }
    }

    public function test_empty_states_explain_next_steps(): void
    {
        $expectations = [
            app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php') => 'Add your first location',
            app_path('Filament/Dashboard/Resources/BusinessProfileSnapshots/Tables/BusinessProfileSnapshotsTable.php') => 'Waiting for Google profile data',
            app_path('Filament/Dashboard/Resources/BusinessProfileSyncRuns/BusinessProfileSyncRunResource.php') => 'Greplio has not imported Google profile data yet',
            (new ReflectionClass(ReviewResource::class))->getFileName() => 'Reviews appear after you add a location',
            (new ReflectionClass(ReviewRequestCampaignResource::class))->getFileName() => 'Configure sender settings and compliance first',
            app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php') => 'Staff tasks turn reviews, risk alerts, and follow-up work into clear assignments',
            app_path('Filament/Dashboard/Resources/BrandVoiceSettings/BrandVoiceSettingResource.php') => 'Brand Voice tells Greplio what kind of business this is',
            (new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName() => 'Add or sync a location first',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php') => 'QR assets give customers a simple scan-to-review link',
            app_path('Filament/Dashboard/Resources/WeeklyReports/Tables/WeeklyReportsTable.php') => 'HQ reports summarize review volume',
        ];

        foreach ($expectations as $path => $copy) {
            $this->assertStringContainsString($copy, file_get_contents($path));
        }
    }

    public function test_google_profile_setup_pages_do_not_render_provider_debug_details(): void
    {
        $sources = [
            app_path('Filament/Dashboard/Resources/BusinessProfileSnapshots/Tables/BusinessProfileSnapshotsTable.php'),
            app_path('Filament/Dashboard/Resources/BusinessProfileSnapshots/Schemas/BusinessProfileSnapshotInfolist.php'),
            app_path('Filament/Dashboard/Resources/BusinessProfileSyncRuns/BusinessProfileSyncRunResource.php'),
        ];

        foreach ($sources as $path) {
            $source = file_get_contents($path);

            $this->assertStringNotContainsString("TextColumn::make('provider_slug')", $source);
            $this->assertStringNotContainsString("TextEntry::make('provider_slug')", $source);
            $this->assertStringNotContainsString("SelectFilter::make('provider_slug')", $source);
        }
    }

    public function test_non_owner_role_does_not_see_owner_only_setup_actions(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(SetupGreplio::class)
            ->assertSee('Send approved review requests')
            ->assertDontSee('Add Location')
            ->assertDontSee('Choose industry setup');
    }

    public function test_normal_customer_surfaces_do_not_expose_internal_google_sync_wording(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('latest Google profile data')
            ->assertSee('Waiting for Google profile data')
            ->assertDontSee('Business Profile Snapshots')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Waiting for Business Profile sync');

        Livewire::test(SetupGreplio::class)
            ->assertSee('Add Location')
            ->assertDontSee('Find location on Google')
            ->assertDontSee('Add location from Google')
            ->assertDontSee('Connect Google Business Profile')
            ->assertDontSee('Business Profile Snapshots')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('DataForSEO');
    }

    public function test_navigation_still_exposes_core_modules_for_owner_without_app_admin_role(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        $this->assertFalse($user->isAdmin());
        $this->assertTrue(SetupGreplio::canAccess());
        $this->assertTrue(LocationResource::canAccess());
        $this->assertTrue(ReviewResource::canAccess());
        $this->assertTrue(ReviewRequestCampaignResource::canAccess());
    }

    public function test_tests_do_not_allow_real_provider_email_or_sms_calls(): void
    {
        Http::preventStrayRequests();

        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(SetupGreplio::class)
            ->assertSee('Set up Greplio');

        $this->assertTrue(true);
    }

    public function test_docs_describe_first_use_setup_flow(): void
    {
        $doc = file_get_contents(base_path('docs/greplio-onboarding-ux.md'));

        $this->assertStringContainsString('The first action is always: `Add Location`.', $doc);
        $this->assertStringContainsString('Manual location add is secondary under More actions.', $doc);
        $this->assertStringContainsString('Required, recommended, and optional setup are labeled separately.', $doc);
        $this->assertStringContainsString('Page subtitles are short, one-sentence explanations of what the page does and what to expect.', $doc);
        $this->assertStringContainsString('Primary save redirects back to the Locations list', $doc);
        $this->assertStringContainsString('Save and add another location', $doc);
        $this->assertStringContainsString('The dashboard opens with an onboarding-first hero.', $doc);
        $this->assertStringContainsString('The dashboard also shows a compact `What needs attention` summary', $doc);
        $this->assertStringContainsString('Official Google rating and total Google reviews must come from the latest Google profile data.', $doc);
        $this->assertStringContainsString('do not show a fake `0.00` rating', $doc);
        $this->assertStringContainsString('Billing pages live under `Billing` below `Settings`.', $doc);
        $this->assertStringContainsString('Customer-facing documentation must be updated whenever Greplio modules, setup order, safety copy, or navigation labels change.', $doc);
        $this->assertStringContainsString('Completion is calculated from existing tenant-scoped records.', $doc);
        $this->assertStringContainsString('Role-Aware Behavior', $doc);
        $this->assertStringContainsString('tomtoe6600@gmail.com', $doc);
    }

    public function test_start_here_navigation_group_is_removed_and_documentation_stays_grouped_late_in_sidebar(): void
    {
        $source = file_get_contents(app_path('Providers/Filament/DashboardPanelProvider.php'));

        $this->assertStringNotContainsString("->label(__('Start Here'))", $source);
        // Step 24A.1 — the customer navigation uses the consolidated groups.
        $this->assertStringContainsString("->label(__('Reputation'))", $source);
        $this->assertStringContainsString("->label(__('Growth'))", $source);
        $this->assertStringContainsString("->label(__('Get More Reviews'))", $source);
        $this->assertStringContainsString("->label(__('Reports'))", $source);
        $this->assertStringContainsString("->label(__('Portfolio'))", $source);
        $this->assertStringContainsString("->label(__('Team'))", $source);
        $this->assertStringContainsString("->label(__('Activity'))", $source);
        $this->assertStringContainsString("->label(__('Settings'))", $source);
        $this->assertStringContainsString("->label(__('Billing'))", $source);
        $this->assertStringContainsString("->label(__('Help'))", $source);
        $this->assertLessThan(
            strpos($source, "->label(__('Billing'))"),
            strpos($source, "->label(__('Settings'))"),
        );
        $this->assertLessThan(
            strpos($source, "->label(__('Help'))"),
            strpos($source, "->label(__('Billing'))"),
        );
    }

    public function test_setup_breadcrumbs_and_navigation_are_under_help(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        $breadcrumbs = (new SetupGreplio)->getBreadcrumbs();

        $this->assertSame('Help', SetupGreplio::getNavigationGroup());
        $this->assertContains('Help', $breadcrumbs);
        $this->assertContains('Setup Greplio', $breadcrumbs);
    }

    public function test_setup_greplio_route_still_works_after_documentation_move(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(1);
        $this->actingAsDashboardUser($user, $tenant);

        $this->get(SetupGreplio::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Set up Greplio');
    }

    private function ownerWithSubscription(int $maxLocations): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $product = Product::factory()->create(['metadata' => ['max_locations' => $maxLocations]]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
            'ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
