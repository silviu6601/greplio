<?php

namespace Tests\Feature;

use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Subscription;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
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
            ->assertSee('Start by adding your first location')
            ->assertSee('Add your first location')
            ->assertSee('Your plan includes 3 monitored locations. You have used 0.');
    }

    public function test_setup_checklist_uses_add_first_location_as_first_action(): void
    {
        [$tenant, $user] = $this->ownerWithSubscription(2);
        $this->actingAsDashboardUser($user, $tenant);

        $items = app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user);

        $this->assertSame('first_location', $items[0]['key']);
        $this->assertSame('Add your first location', $items[0]['action_label']);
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

        $this->assertTrue($items['first_location']['completed']);
        $this->assertTrue($items['industry_setup']['completed']);
        $this->assertTrue($items['brand_voice']['completed']);
        $this->assertTrue($items['review_request_readiness']['completed']);
    }

    public function test_empty_states_explain_next_steps(): void
    {
        $expectations = [
            app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php') => 'Start by adding your first location',
            (new ReflectionClass(ReviewResource::class))->getFileName() => 'Reviews appear after you add a location',
            (new ReflectionClass(ReviewRequestCampaignResource::class))->getFileName() => 'Configure sender settings and compliance first',
            app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php') => 'Staff tasks turn reviews, risk alerts, and follow-up work into clear assignments',
            app_path('Filament/Dashboard/Resources/BrandVoiceSettings/BrandVoiceSettingResource.php') => 'Brand voice tells Greplio how reply drafts should sound',
            (new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName() => 'Add or sync a location first',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php') => 'QR assets give customers a simple scan-to-review link',
            app_path('Filament/Dashboard/Resources/WeeklyReports/Tables/WeeklyReportsTable.php') => 'HQ reports summarize review volume',
        ];

        foreach ($expectations as $path => $copy) {
            $this->assertStringContainsString($copy, file_get_contents($path));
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
            ->assertDontSee('Add your first location')
            ->assertDontSee('Choose industry setup');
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

        $this->assertStringContainsString('The first action is always: `Add your first location`.', $doc);
        $this->assertStringContainsString('Completion is calculated from existing tenant-scoped records.', $doc);
        $this->assertStringContainsString('Role-Aware Behavior', $doc);
        $this->assertStringContainsString('tomtoe6600@gmail.com', $doc);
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
