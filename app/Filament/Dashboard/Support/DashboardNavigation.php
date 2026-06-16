<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\Users;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReferralRewards\ReferralRewardResource;
use App\Filament\Dashboard\Resources\Referrals\ReferralResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Resources\Roles\RoleResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Teams\TeamResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use Filament\Facades\Filament;

class DashboardNavigation
{
    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function reviews(): array
    {
        return self::filter([
            self::resource(__('All Reviews'), __('Read, filter, and inspect imported reviews.'), ReviewResource::class),
            self::resource(__('Needs Reply'), __('Find reviews that need a response or reply draft.'), ReviewReplyDraftResource::class),
            self::resource(__('Risk Alerts'), __('Review urgent reputation risks before they escalate.'), ReviewRiskAlertResource::class),
            self::resource(__('AI Reply Drafts'), __('Review and copy safe, brand-aware draft replies.'), ReviewReplyDraftResource::class),
            self::resource(__('Reportable Reviews'), __('Assess reviews that may qualify for reporting.'), ReviewReportabilityAnalysisResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function reviewGrowth(): array
    {
        return self::filter([
            self::resource(__('QR Review Assets'), __('Create printable signs and cards for honest reviews.'), ReviewRequestAssetResource::class),
            self::resource(__('Review Requests'), __('Send compliant review request campaigns.'), ReviewRequestCampaignResource::class),
            self::resource(__('Templates'), __('Manage reusable request wording.'), ReviewRequestTemplateResource::class),
            self::resource(__('Recipients'), __('Manage eligible review request recipients.'), ReviewRequestRecipientResource::class),
            self::resource(__('Sending Settings'), __('Configure email, SMS, and compliance settings.'), ReviewRequestSendingSettingResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function locations(): array
    {
        return self::filter([
            self::resource(__('Locations'), __('Manage monitored locations and assignments.'), LocationResource::class),
            self::resource(__('Google Profiles'), __('Review connected Google profile health and details.'), BusinessProfileSnapshotResource::class),
            self::resource(__('Location Tasks'), __('Track location-specific reputation work.'), ReputationTaskResource::class),
            self::resource(__('SEO Suggestions'), __('Review profile and local SEO suggestions.'), LocationSeoSuggestionResource::class),
            self::resource(__('SEO Opportunities'), __('Track seasonal and event-based local opportunities.'), LocationSeoEventOpportunityResource::class),
            self::resource(__('Growth Plans'), __('Review location growth plans and next actions.'), LocationGrowthPlanResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function reports(): array
    {
        return self::filter([
            self::resource(__('HQ Reports'), __('Review weekly HQ reports across ratings, reviews, risks, and tasks.'), WeeklyReportResource::class),
        ]);
    }

    /**
     * @return array<int, array{title: string, links: array<int, array{label: string, description: string, url: string}>}>
     */
    public static function settings(): array
    {
        $sections = [
            [
                'title' => __('Team'),
                'links' => self::filter([
                    self::page(__('Users'), __('Manage workspace members.'), Users::class),
                    self::resource(__('Invitations'), __('Invite team members and assign access.'), InvitationResource::class),
                    self::resource(__('Teams'), __('Group members by team when enabled.'), TeamResource::class),
                    self::resource(__('Roles'), __('Manage tenant roles when enabled.'), RoleResource::class),
                ]),
            ],
            [
                'title' => __('Brand and AI'),
                'links' => self::filter([
                    self::resource(__('Brand Voice'), __('Set tone and language for reply drafts.'), BrandVoiceSettingResource::class),
                    self::resource(__('AI Replies'), __('Configure how Greplio drafts review responses.'), AiReplySettingResource::class),
                    self::resource(__('Industry Setup'), __('Tune templates and risks for your industry.'), IndustryOnboardingSettingResource::class),
                    self::resource(__('Notification Preferences'), __('Choose where alerts and reports are delivered.'), AlertNotificationPreferenceResource::class),
                ]),
            ],
            [
                'title' => __('Billing'),
                'links' => self::filter([
                    self::resource(__('Orders'), __('Review one-time purchases.'), OrderResource::class),
                    self::resource(__('Subscriptions'), __('Manage subscription status and plan changes.'), SubscriptionResource::class),
                    self::resource(__('Payments'), __('Review payment transactions.'), TransactionResource::class),
                ]),
            ],
            [
                'title' => __('Help'),
                'links' => self::filter([
                    self::page(__('How Greplio Works'), __('Read plain-language operating guidance.'), GreplioDocumentation::class),
                    self::resource(__('My Referrals'), __('Share Greplio and track referrals.'), ReferralResource::class),
                    self::resource(__('My Rewards'), __('Track referral rewards.'), ReferralRewardResource::class),
                ]),
            ],
        ];

        if (self::canViewAdvanced()) {
            $sections[] = [
                'title' => __('Advanced'),
                'links' => self::filter([
                    self::resource(__('Advanced Monitoring Settings'), __('Manage monitoring internals for support/debug use.'), LocationMonitoringSettingResource::class),
                    self::resource(__('Review Syncs'), __('Inspect review sync history.'), ReviewSyncRunResource::class),
                    self::resource(__('Profile Syncs'), __('Inspect Google profile sync history.'), BusinessProfileSyncRunResource::class),
                    self::resource(__('Google Profiles'), __('Inspect stored Google profile snapshots.'), BusinessProfileSnapshotResource::class),
                    self::resource(__('Notifications'), __('Audit in-app notification delivery.'), AlertNotificationDeliveryResource::class),
                    self::resource(__('Alerts'), __('Inspect generated alert records.'), GreplioAlertResource::class),
                ]),
            ];
        }

        return array_values(array_filter($sections, fn (array $section): bool => $section['links'] !== []));
    }

    public static function canViewAdvanced(): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            || filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }

    /**
     * @param  class-string  $resource
     * @return array{label: string, description: string, url: string}|null
     */
    private static function resource(string $label, string $description, string $resource): ?array
    {
        if (! $resource::canAccess()) {
            return null;
        }

        return [
            'label' => $label,
            'description' => $description,
            'url' => $resource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()),
        ];
    }

    /**
     * @param  class-string  $page
     * @return array{label: string, description: string, url: string}|null
     */
    private static function page(string $label, string $description, string $page): ?array
    {
        if (! $page::canAccess()) {
            return null;
        }

        return [
            'label' => $label,
            'description' => $description,
            'url' => $page::getUrl([], true, 'dashboard', tenant: Filament::getTenant()),
        ];
    }

    /**
     * @param  array<int, array{label: string, description: string, url: string}|null>  $links
     * @return array<int, array{label: string, description: string, url: string}>
     */
    private static function filter(array $links): array
    {
        return array_values(array_filter($links));
    }
}
