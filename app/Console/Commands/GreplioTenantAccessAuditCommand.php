<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Constants\SubscriptionConstants;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use ReflectionClass;

#[Signature('greplio:tenant-access-audit {--email= : Customer email} {--tenant= : Tenant id, uuid, domain, or name} {--json : Emit machine-readable JSON} {--include-navigation=true : Include resource navigation registration status}')]
#[Description('Audit safe Greplio tenant dashboard role, permission, onboarding, location, and navigation access for a customer.')]
class GreplioTenantAccessAuditCommand extends Command
{
    public function handle(TenantPermissionService $permissions, LocationAccessService $locationAccess): int
    {
        if (! filled($this->option('email')) && ! filled($this->option('tenant'))) {
            $this->error('Provide --email or --tenant.');

            return self::FAILURE;
        }

        $user = $this->user();
        $tenant = $this->tenant($user);

        $payload = [
            'user_exists' => $user !== null,
            'tenant_exists' => $tenant !== null,
        ];

        if ($user !== null) {
            $payload['user'] = [
                'id' => $user->id,
                'email' => $user->email,
                'is_app_admin_reference_only' => (bool) $user->is_admin,
            ];
        }

        if ($tenant === null || $user === null) {
            return $this->emit($payload, self::FAILURE);
        }

        $tenantUser = $user->tenants()->whereKey($tenant->id)->first()?->pivot;
        $roles = $permissions->getTenantUserRoles($tenant, $user);
        $permissionNames = $tenantUser?->getAllPermissions()?->pluck('name')->sort()->values()->all() ?? [];
        $subscription = $tenant->subscriptions()->with('plan.product')->latest('created_at')->first();
        $belongsToTenant = $tenantUser !== null;
        $isOwner = count(array_intersect($roles, TenancyPermissionConstants::ownerRoleNames())) > 0;

        Auth::login($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $payload += [
            'tenant' => [
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'name' => $tenant->name,
            ],
            'subscription' => [
                'status' => $subscription?->status,
                'product_name' => $subscription?->plan?->product?->name,
                'plan_name' => $subscription?->plan?->name,
                'is_active_or_billable' => $subscription !== null && in_array($subscription->status, SubscriptionConstants::SUBSCRIPTION_STATUS_THAT_ARE_NOT_DEAD, true),
            ],
            'belongs_to_tenant' => $belongsToTenant,
            'tenant_roles' => $roles,
            'tenant_permissions' => $permissionNames,
            'is_tenant_owner_admin_hq_admin' => $isOwner,
            'is_app_admin_reference_only' => (bool) $user->is_admin,
            'onboarding' => [
                'saasykit_filament_onboarding_plugin_configured' => false,
                'mandatory_onboarding_gate_configured' => false,
                'industry_settings_exists' => $tenant->industryOnboardingSetting()->exists(),
            ],
            'location_access' => [
                'assigned_location_count' => $locationAccess->assignedLocationIds($user, $tenant)->count(),
                'accessible_location_count' => $locationAccess->accessibleLocationIds($user, $tenant)->count(),
                'has_full_location_access' => $locationAccess->canViewAllLocations($user, $tenant),
                'active_locations_count' => $tenant->locations()->where('status', LocationStatus::ACTIVE)->count(),
            ],
            'resources' => $this->resources($permissions, $tenant, $user),
        ];

        Auth::logout();

        return $this->emit($payload, self::SUCCESS);
    }

    private function user(): ?User
    {
        if (! filled($this->option('email'))) {
            return null;
        }

        return User::query()->where('email', (string) $this->option('email'))->first();
    }

    private function tenant(?User $user): ?Tenant
    {
        $identifier = $this->option('tenant');

        if (filled($identifier)) {
            $identifier = (string) $identifier;

            return Tenant::query()
                ->when(is_numeric($identifier), fn ($query) => $query->whereKey($identifier))
                ->orWhere('uuid', $identifier)
                ->orWhere('domain', $identifier)
                ->orWhere('name', $identifier)
                ->first();
        }

        return $user?->tenants()->orderByPivot('is_default', 'desc')->orderBy('tenants.id')->first();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function resources(TenantPermissionService $permissions, Tenant $tenant, User $user): array
    {
        return collect($this->resourceMap())
            ->mapWithKeys(function (array $data, string $key) use ($permissions, $tenant, $user): array {
                $class = $data['class'];
                $visible = class_exists($class) && $class::canAccess();

                return [$key => [
                    'label' => $data['label'],
                    'visible_authorized' => $visible,
                    'required_permission' => $data['permission'],
                    'has_required_permission' => $data['permission'] === null || $permissions->tenantUserHasPermissionTo($tenant, $user, $data['permission']),
                    'registers_navigation' => $this->includeNavigation() ? $this->registersNavigation($class) : null,
                    'reason' => $visible ? 'visible' : $this->hiddenReason($data['permission'], $permissions, $tenant, $user),
                ]];
            })
            ->all();
    }

    /**
     * @return array<string, array{label: string, class: class-string, permission: string|null}>
     */
    private function resourceMap(): array
    {
        return [
            'multi_location_dashboard' => ['label' => 'Multi-location dashboard', 'class' => Overview::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'locations' => ['label' => 'Locations', 'class' => LocationResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS],
            'reviews' => ['label' => 'Google review monitoring', 'class' => ReviewResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'ai_replies' => ['label' => 'AI review reply drafts', 'class' => ReviewReplyDraftResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'risky_alerts' => ['label' => 'Risky review alerts', 'class' => ReviewRiskAlertResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'review_requests' => ['label' => 'Email/SMS review requests', 'class' => ReviewRequestCampaignResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS],
            'qr_assets' => ['label' => 'QR review assets', 'class' => ReviewRequestAssetResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'brand_voice' => ['label' => 'Reply style settings', 'class' => BrandVoiceSettingResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS],
            'ai_reply_settings' => ['label' => 'AI reply settings', 'class' => AiReplySettingResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS],
            'staff_tasks' => ['label' => 'Staff reminders/tasks', 'class' => ReputationTaskResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'google_profile_local_seo' => ['label' => 'Google profile/local SEO', 'class' => BusinessProfileSnapshotResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS],
            'local_seo_tasks' => ['label' => 'Local SEO tasks', 'class' => LocationSeoSuggestionResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS],
            'location_scorecards' => ['label' => 'Location scorecards', 'class' => Overview::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'hq_reports' => ['label' => 'Weekly HQ reports', 'class' => WeeklyReportResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
            'industry_onboarding' => ['label' => 'Industry onboarding templates', 'class' => IndustryOnboardingSettingResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS],
            'notifications' => ['label' => 'Greplio notifications', 'class' => AlertNotificationDeliveryResource::class, 'permission' => null],
            'notification_preferences' => ['label' => 'Notification preferences', 'class' => AlertNotificationPreferenceResource::class, 'permission' => null],
            'greplio_alerts' => ['label' => 'Greplio alerts', 'class' => GreplioAlertResource::class, 'permission' => TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS],
        ];
    }

    private function hiddenReason(?string $permission, TenantPermissionService $permissions, Tenant $tenant, User $user): string
    {
        if (! $user->canAccessTenant($tenant)) {
            return 'user_not_in_tenant';
        }

        if ($permission !== null && ! $permissions->tenantUserHasPermissionTo($tenant, $user, $permission)) {
            return 'missing_permission: '.$permission;
        }

        return 'resource_gate_denied';
    }

    private function registersNavigation(string $class): ?bool
    {
        if (! class_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->hasProperty('shouldRegisterNavigation')) {
            return true;
        }

        $property = $reflection->getProperty('shouldRegisterNavigation');
        $property->setAccessible(true);

        return (bool) $property->getValue();
    }

    private function includeNavigation(): bool
    {
        return filter_var($this->option('include-navigation'), FILTER_VALIDATE_BOOL);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emit(array $payload, int $status): int
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT);
        $this->line($json === false ? '{}' : $json);

        return $status;
    }
}
