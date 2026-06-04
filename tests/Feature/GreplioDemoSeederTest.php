<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\AlertNotificationPreference;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use Database\Seeders\GreplioDemoSeeder;
use Filament\Facades\Filament;

class GreplioDemoSeederTest extends FeatureTest
{
    public function test_greplio_demo_seeder_creates_expected_tenant_scoped_records(): void
    {
        $this->seed(GreplioDemoSeeder::class);

        $tenant = Tenant::query()
            ->where('domain', 'greplio-demo')
            ->first();

        $this->assertNotNull($tenant);
        $this->assertSame(4, Location::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThanOrEqual(20, Review::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_answered', false)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_answered', true)->count());
        $this->assertGreaterThan(0, Review::query()->where('tenant_id', $tenant->id)->where('is_risky', true)->count());
        $this->assertGreaterThan(0, ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->where('status', ReviewRiskAlertStatus::OPEN)->count());
        $this->assertGreaterThan(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('status', ReviewReplyDraftStatus::DRAFT)->count());
        $this->assertGreaterThan(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)->count());
        $this->assertSame(1, BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(4, ReviewRequestAsset::query()->where('tenant_id', $tenant->id)->where('status', ReviewRequestAssetStatus::ACTIVE)->count());
        $this->assertGreaterThanOrEqual(12, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(4, ReviewSyncRun::query()->where('tenant_id', $tenant->id)->where('provider_slug', 'google')->count());
        $this->assertSame(4, ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('provider_slug', 'google')
            ->where('external_id_type', 'place_id')
            ->whereNotNull('place_id')
            ->count());
        $this->assertSame(4, Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('formatted_address')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereNotNull('google_maps_url')
            ->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->where('enabled', true)
            ->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::EMAIL)
            ->where('enabled', false)
            ->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::TELEGRAM)
            ->where('enabled', false)
            ->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::WEB_PUSH)
            ->where('enabled', false)
            ->count());
        $this->assertGreaterThan(0, AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::CUSTOM_WEBHOOK)
            ->where('enabled', false)
            ->count());
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::WEEKLY)
            ->where('location_scope', ReportLocationScope::ALL)
            ->count());
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::DAILY)
            ->where('location_scope', ReportLocationScope::SINGLE)
            ->count());
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::MONTHLY)
            ->where('location_scope', ReportLocationScope::SELECTED)
            ->count());

        $otherTenant = $this->createTenant();

        $this->assertSame(0, Review::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReviewRiskAlert::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $otherTenant->id)->count());
        $this->assertSame(0, ReputationTask::query()->where('tenant_id', $otherTenant->id)->count());
    }

    public function test_greplio_demo_user_can_access_greplio_dashboard_resources(): void
    {
        $this->seed(GreplioDemoSeeder::class);

        $tenant = Tenant::query()
            ->where('domain', 'greplio-demo')
            ->firstOrFail();
        $user = User::query()
            ->where('email', 'demo@greplio.test')
            ->firstOrFail();
        $tenantUser = $user->tenants()
            ->where('tenant_id', $tenant->id)
            ->first()
            ->pivot;

        foreach ($this->requiredDemoPermissions() as $permission) {
            $this->assertTrue($tenantUser->hasPermissionTo($permission), "Demo user is missing [{$permission}].");
        }

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        foreach ($this->greplioResources() as $resource) {
            $this->assertTrue($resource::canAccess(), $resource.' is not accessible to the demo user.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function requiredDemoPermissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        ];
    }

    /**
     * @return array<int, class-string>
     */
    private function greplioResources(): array
    {
        return [
            LocationResource::class,
            ReviewResource::class,
            ReviewRiskAlertResource::class,
            ReviewReplyDraftResource::class,
            ReviewSyncRunResource::class,
            ReviewRequestAssetResource::class,
            ReputationTaskResource::class,
            WeeklyReportResource::class,
            AlertNotificationPreferenceResource::class,
            BrandVoiceSettingResource::class,
            IndustryOnboardingSettingResource::class,
        ];
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
