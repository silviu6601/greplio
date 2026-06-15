<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioDocumentationPageTest extends FeatureTest
{
    public function test_documentation_page_explains_greplio_in_plain_language(): void
    {
        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioDocumentation::class)
            ->assertSee('What Greplio does')
            ->assertSee('Once a location is connected, Greplio starts monitoring automatically.')
            ->assertSee('Greplio pulls recent reviews and profile data first.')
            ->assertSee('Dashboard Google rating and total reviews come from the latest Business Profile snapshot.')
            ->assertSee('The latest 10 synced reviews are not official rating data.')
            ->assertSee('QR scan and review request funnel stages appear only when Greplio has real tracked data for those stages.')
            ->assertSee('Recent review rows show what Greplio imported recently and may be only a sample.')
            ->assertSee('Ratings may show waiting for sync until profile data finishes importing.')
            ->assertSee('Connect your Google Business Profile.')
            ->assertSee('QR assets are the easiest first growth tool.')
            ->assertSee('Email/SMS review requests are optional.')
            ->assertSee('Review requests and QR assets do not change your rating directly; they help ask customers for honest feedback.')
            ->assertSee('Greplio does not post changes to Google automatically.')
            ->assertSee('Active locations refresh daily by default. Monitoring settings are advanced and usually not needed.')
            ->assertSee('AI replies are drafts. A person should review before publishing.')
            ->assertSee('Plans are based on monitored locations.')
            ->assertSee('Users do not increase the location limit.')
            ->assertSee('Empty pages usually mean data has not synced yet or setup is not complete.');
    }

    public function test_documentation_is_visible_to_non_owner_tenant_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->assertTrue(GreplioDocumentation::canAccess());
        Livewire::test(GreplioDocumentation::class)
            ->assertSee('How Greplio Works');
    }

    public function test_billing_resources_use_billing_navigation_group(): void
    {
        $this->assertSame('Billing', OrderResource::getNavigationGroup());
        $this->assertSame('Billing', SubscriptionResource::getNavigationGroup());
        $this->assertSame('Billing', TransactionResource::getNavigationGroup());
        $this->assertSame('Payments', TransactionResource::getNavigationLabel());
    }

    public function test_tooltip_and_table_hint_sources_cover_key_fields(): void
    {
        $expectations = [
            app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php') => 'Shows whether this location is ready, waiting, complete, or needs attention.',
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/ReviewRequestCampaignResource.php') => 'Customers selected for this request.',
            app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php') => 'When the task should be completed.',
            app_path('Filament/Dashboard/Resources/BusinessProfileSnapshots/Tables/BusinessProfileSnapshotsTable.php') => 'When Greplio last imported data for this item.',
            app_path('Filament/Dashboard/Resources/BrandVoiceSettings/BrandVoiceSettingResource.php') => 'Friendly, calm, professional, premium...',
            app_path('Filament/Dashboard/Resources/IndustryOnboardingSettings/IndustryOnboardingSettingResource.php') => 'Industry changes risk words, reply examples, tasks, and review request language.',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php') => 'Creates printable signs or cards for honest feedback.',
            app_path('Filament/Dashboard/Resources/LocationMonitoringSettings/Schemas/LocationMonitoringSettingForm.php') => 'Greplio monitors active locations daily by default.',
        ];

        foreach ($expectations as $path => $copy) {
            $this->assertStringContainsString($copy, file_get_contents($path));
        }
    }

    public function test_monitoring_settings_are_advanced_and_hidden_from_normal_navigation(): void
    {
        config()->set('services.dataforseo.debug', false);
        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame('Advanced Monitoring Settings', LocationMonitoringSettingResource::getNavigationLabel());
        $this->assertFalse(LocationMonitoringSettingResource::shouldRegisterNavigation());
    }

    public function test_no_real_provider_calls_are_made(): void
    {
        Http::preventStrayRequests();

        [$tenant, $user] = $this->tenantUser();
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioDocumentation::class)
            ->assertSee('What Greplio does');

        $this->assertTrue(true);
    }

    private function tenantUser(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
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
