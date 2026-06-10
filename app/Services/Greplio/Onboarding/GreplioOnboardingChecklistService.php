<?php

namespace App\Services\Greplio\Onboarding;

use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Users;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\AlertNotificationPreference;
use App\Models\ExternalLocationIdentity;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\TenantPermissionService;

class GreplioOnboardingChecklistService
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService,
        private ReviewRequestSendingReadinessService $readinessService,
    ) {}

    /**
     * @return array<int, array{key: string, title: string, description: string, completed: bool, action_label: string, action_url: ?string, category: string}>
     */
    public function checklistForTenant(Tenant $tenant, User $user): array
    {
        return [
            $this->item($tenant, $user, 'first_location', __('Add first location'), __('Create the first business location Greplio should manage.'), $this->hasLocation($tenant), __('Add location'), LocationResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS, 'foundation'),
            $this->item($tenant, $user, 'business_profile_identity', __('Connect Google/business profile identity'), __('Link at least one external business profile identity to a location.'), $this->hasExternalIdentity($tenant), __('Connect profile'), LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES, 'foundation'),
            $this->item($tenant, $user, 'first_review_sync', __('Run first review sync'), __('Sync reviews or create the first review sync run.'), $this->hasReviewSync($tenant), __('Review syncs'), ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS, 'reviews'),
            $this->item($tenant, $user, 'review_request_sender', __('Configure review request sender settings'), __('Set up a safe email or SMS sender for review requests.'), $this->hasReviewRequestSender($tenant), __('Sender settings'), ReviewRequestSendingSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS, 'growth'),
            $this->item($tenant, $user, 'review_request_campaign', __('Create first review request template/campaign'), __('Create a safe review request template or campaign.'), $this->hasReviewRequestTemplateOrCampaign($tenant), __('Create campaign'), ReviewRequestCampaignResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS, 'growth'),
            $this->item($tenant, $user, 'qr_review_asset', __('Create/download QR review asset'), __('Create a QR review asset customers can scan.'), $this->hasQrAsset($tenant), __('Create QR asset'), ReviewRequestAssetResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'growth'),
            $this->item($tenant, $user, 'notification_channels', __('Configure notification channels'), __('Enable at least one safe notification delivery channel.'), $this->hasNotificationChannel($tenant), __('Notification settings'), ReviewRequestSendingSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS, 'notifications'),
            $this->item($tenant, $user, 'notification_preferences', __('Set notification preferences'), __('Choose which Greplio events should notify the team.'), $this->hasNotificationPreference($tenant), __('Notification preferences'), AlertNotificationPreferenceResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'notifications'),
            $this->item($tenant, $user, 'invite_team_member', __('Invite team member'), __('Add or invite another workspace user.'), $this->hasTeamMemberOrInvitation($tenant), __('Invite user'), $this->teamUrl($tenant, $user), TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS, 'team'),
            $this->item($tenant, $user, 'assign_locations', __('Assign users/teams to locations'), __('Give users or teams access to the locations they manage.'), $this->hasLocationAssignment($tenant), __('Manage locations'), LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS, 'team'),
            $this->item($tenant, $user, 'first_completed_task', __('Complete first reputation task'), __('Finish a staff task to confirm the operations workflow.'), $this->hasCompletedTask($tenant), __('Staff tasks'), ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'operations'),
        ];
    }

    public function canViewChecklist(Tenant $tenant, User $user): bool
    {
        if (! $user->canAccessTenant($tenant)) {
            return false;
        }

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS);
    }

    private function item(Tenant $tenant, User $user, string $key, string $title, string $description, bool $completed, string $actionLabel, ?string $actionUrl, string $permission, string $category): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'description' => $description,
            'completed' => $completed,
            'action_label' => $actionLabel,
            'action_url' => $this->canUseAction($tenant, $user, $permission) ? $actionUrl : null,
            'category' => $category,
        ];
    }

    private function canUseAction(Tenant $tenant, User $user, string $permission): bool
    {
        return $user->canAccessTenant($tenant)
            && $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, $permission);
    }

    private function hasLocation(Tenant $tenant): bool
    {
        return Location::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasExternalIdentity(Tenant $tenant): bool
    {
        return ExternalLocationIdentity::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasReviewSync(Tenant $tenant): bool
    {
        return Review::query()->where('tenant_id', $tenant->id)->exists()
            || ReviewSyncRun::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasReviewRequestSender(Tenant $tenant): bool
    {
        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first();

        return $this->readinessService->checkEmailSetting($setting)['is_ready']
            || $this->readinessService->checkSmsSetting($setting)['is_ready'];
    }

    private function hasReviewRequestTemplateOrCampaign(Tenant $tenant): bool
    {
        return ReviewRequestTemplate::query()->where('tenant_id', $tenant->id)->exists()
            || ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasQrAsset(Tenant $tenant): bool
    {
        return ReviewRequestAsset::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasNotificationChannel(Tenant $tenant): bool
    {
        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first();

        return $setting !== null && (
            ($setting->email_enabled && filled($setting->smtp_host) && filled($setting->from_email))
            || ($setting->sms_enabled && filled($setting->twilio_account_sid_encrypted) && (filled($setting->twilio_from_number) || filled($setting->sms_from_number) || filled($setting->twilio_messaging_service_sid_encrypted)))
            || ($setting->slack_enabled && filled($setting->slack_webhook_url_encrypted))
            || ($setting->teams_enabled && filled($setting->teams_webhook_url_encrypted))
        );
    }

    private function hasNotificationPreference(Tenant $tenant): bool
    {
        return AlertNotificationPreference::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasTeamMemberOrInvitation(Tenant $tenant): bool
    {
        return $tenant->users()->count() > 1
            || Invitation::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasLocationAssignment(Tenant $tenant): bool
    {
        return LocationUserAssignment::query()->where('tenant_id', $tenant->id)->exists()
            || LocationTeamAssignment::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasCompletedTask(Tenant $tenant): bool
    {
        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ReputationTaskStatus::COMPLETED)
            ->exists();
    }

    private function teamUrl(Tenant $tenant, User $user): ?string
    {
        if (config('app.allow_tenant_invitations', false) && $this->canUseAction($tenant, $user, TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS)) {
            return InvitationResource::getUrl('create', [], true, 'dashboard', tenant: $tenant);
        }

        if ($this->canUseAction($tenant, $user, TenancyPermissionConstants::PERMISSION_MANAGE_TEAM)) {
            return Users::getUrl([], true, 'dashboard', tenant: $tenant);
        }

        return null;
    }
}
