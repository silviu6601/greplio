<?php

namespace App\Services\Greplio\Onboarding;

use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\Users;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\AlertNotificationPreference;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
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
use App\Services\Greplio\Billing\LocationEntitlementService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\TenantPermissionService;

class GreplioOnboardingChecklistService
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService,
        private ReviewRequestSendingReadinessService $readinessService,
        private LocationEntitlementService $locationEntitlementService,
    ) {}

    /**
     * @return array<int, array{key: string, title: string, description: string, expectation: string, completed: bool, status: string, action_label: string, action_url: ?string, category: string, skippable: bool, meta: array<string, mixed>}>
     */
    public function checklistForTenant(Tenant $tenant, User $user): array
    {
        if (! $this->isOwnerSetupUser($tenant, $user)) {
            return $this->roleAwareChecklist($tenant, $user);
        }

        return [
            $this->item($tenant, $user, 'google_profile', __('Step 1: Connect Google Business Profile'), __('This lets Greplio find your business, import profile data, and start review monitoring.'), __('Greplio will create or update the monitored location from Google profile data.'), $this->hasLocation($tenant) && ($this->hasExternalIdentity($tenant) || $this->hasReviewSync($tenant)), __('Connect Google Business Profile'), LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS, 'foundation', false, [
                'requirement_label' => __('Required'),
                'plan_limit' => $this->planLimitText($tenant),
                'secondary_action_label' => __('Add manually'),
                'secondary_action_url' => LocationResource::getUrl('create', [], true, 'dashboard', tenant: $tenant),
            ]),
            $this->item($tenant, $user, 'confirm_location', __('Step 2: Confirm location details'), __('Review name, address, phone, website, and review link so reports and QR assets are accurate.'), __('Correct location details make review links, scorecards, reports, and tasks more reliable.'), $this->hasLocation($tenant), __('Review locations'), LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS, 'foundation', false, ['requirement_label' => __('Required')]),
            $this->item($tenant, $user, 'industry_setup', __('Step 3: Choose your industry'), __('Industry settings tune risk words, reply examples, task ideas, and review request language.'), __('You can change this later if the business type is not an exact match.'), $this->hasIndustrySetup($tenant), __('Choose industry'), IndustryOnboardingSettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS, 'settings', false, ['requirement_label' => __('Recommended')]),
            $this->item($tenant, $user, 'brand_voice', __('Step 4: Set brand voice'), __('Tell Greplio how public replies should sound and which phrases to avoid.'), __('AI replies are drafts and still require human review before publishing.'), $this->hasBrandVoice($tenant), __('Save brand voice'), BrandVoiceSettingResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS, 'settings', false, ['requirement_label' => __('Recommended')]),
            $this->item($tenant, $user, 'qr_review_assets', __('Step 5: QR Review Assets'), __('Download QR signs and cards so customers can leave honest feedback without setting up email or SMS yet.'), __('QR Review Assets are an optional, easy first growth tool.'), $this->hasQrAsset($tenant), __('Create QR asset'), ReviewRequestAssetResource::getUrl('create', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS, 'growth', true, ['requirement_label' => __('Optional - easy first growth tool')]),
            $this->item($tenant, $user, 'review_request_readiness', __('Step 6: Configure review requests'), __('Set up email/SMS senders and compliance rules when you are ready to request honest feedback.'), __('Ask eligible customers for honest feedback. Do not ask only happy customers or request 5-star reviews.'), $this->hasReviewRequestReadiness($tenant), __('Configure review requests'), ReviewRequestSendingSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS, 'growth', true, ['requirement_label' => __('Optional - safe to skip for now')]),
            $this->item($tenant, $user, 'invite_team_member', __('Step 7: Invite your team'), __('Invite managers or staff when you want locations to complete tasks and review drafts.'), __('You can skip this while setting up a single-owner workspace.'), $this->hasTeamMemberOrInvitation($tenant), __('Invite team member'), $this->teamUrl($tenant, $user), TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS, 'team', true, ['requirement_label' => __('Optional for single-owner workspaces')]),
            $this->item($tenant, $user, 'view_dashboard', __('Step 8: View your dashboard'), __('Once data syncs, this shows ratings, reviews, risks, tasks, scorecards, and reports.'), __('New charts fill in after a location is connected and review/profile data has synced.'), $this->hasLocation($tenant), __('View dashboard'), Overview::getUrl([], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'finish', true, ['requirement_label' => __('Available after setup starts')]),
        ];
    }

    public function canViewChecklist(Tenant $tenant, User $user): bool
    {
        return $user->canAccessTenant($tenant);
    }

    public function isOwnerSetupUser(Tenant $tenant, User $user): bool
    {
        if (! $user->canAccessTenant($tenant)) {
            return false;
        }

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS);
    }

    private function item(Tenant $tenant, User $user, string $key, string $title, string $description, string $expectation, bool $completed, string $actionLabel, ?string $actionUrl, ?string $permission, string $category, bool $skippable = false, array $meta = []): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'description' => $description,
            'expectation' => $expectation,
            'completed' => $completed,
            'status' => $completed ? __('Complete') : __('Not started'),
            'action_label' => $actionLabel,
            'action_url' => $permission === null || $this->canUseAction($tenant, $user, $permission) ? $actionUrl : null,
            'category' => $category,
            'skippable' => $skippable,
            'meta' => $meta,
        ];
    }

    /**
     * @return array<int, array{key: string, title: string, description: string, expectation: string, completed: bool, status: string, action_label: string, action_url: ?string, category: string, skippable: bool, meta: array<string, mixed>}>
     */
    private function roleAwareChecklist(Tenant $tenant, User $user): array
    {
        if ($this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS)) {
            return [
                $this->item($tenant, $user, 'assigned_locations', __('Check assigned locations'), __('Start with the locations you manage.'), __('If a location is missing, ask the workspace owner to assign it.'), $this->hasLocation($tenant), __('View locations'), LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS, 'location'),
                $this->item($tenant, $user, 'staff_tasks', __('Work staff tasks'), __('Tasks turn reviews, alerts, and follow-ups into clear work for the team.'), __('New tasks appear after reviews are synced or managers create manual tasks.'), $this->hasCompletedTask($tenant), __('View tasks'), ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'operations'),
            ];
        }

        if ($this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS)) {
            return [
                $this->item($tenant, $user, 'review_request_help', __('Send approved review requests'), __('Use approved campaigns and eligible customers only.'), __('A manager must configure sending settings and compliance before requests can go out.'), false, __('View review requests'), ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS, 'growth'),
                $this->item($tenant, $user, 'staff_tasks', __('Complete assigned tasks'), __('Tasks show the next review or follow-up work assigned to you.'), __('Mark tasks complete when the work is done.'), $this->hasCompletedTask($tenant), __('View tasks'), ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'operations'),
            ];
        }

        return [
            $this->item($tenant, $user, 'read_only_dashboard', __('View reports and trends'), __('Use dashboards and HQ reports to understand reviews, alerts, and location performance.'), __('Setup actions are hidden for read-only users.'), $this->hasLocation($tenant), __('View dashboard'), Overview::getUrl([], true, 'dashboard', tenant: $tenant), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS, 'reports'),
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

    private function hasReviewRequestReadiness(Tenant $tenant): bool
    {
        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first();

        return $this->hasReviewRequestSender($tenant) && $setting?->compliance_acknowledged_at !== null;
    }

    private function hasIndustrySetup(Tenant $tenant): bool
    {
        return IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->exists();
    }

    private function hasBrandVoice(Tenant $tenant): bool
    {
        return BrandVoiceSetting::query()->where('tenant_id', $tenant->id)->exists();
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

    private function planLimitText(Tenant $tenant): string
    {
        $summary = $this->locationEntitlementService->summary($tenant);

        if ($summary['is_unlimited_or_enterprise']) {
            return __('Your plan includes unlimited monitored locations.');
        }

        return __('Your plan includes :max monitored locations. You have used :current.', [
            'max' => $summary['max_locations'],
            'current' => $summary['current_location_count'],
        ]);
    }
}
