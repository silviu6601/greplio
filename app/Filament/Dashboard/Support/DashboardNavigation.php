<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Filament\Dashboard\Pages\TenantSettings;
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
use Throwable;

class DashboardNavigation
{
    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function commandCenterSections(): array
    {
        return self::filterSections([
            self::section(__('Command Center'), __('Start from the daily summary, then open the detailed page that needs work.'), [
                self::pageLink(__('Setup Greplio'), __('Connect Google, confirm locations, and finish safe setup steps.'), SetupGreplio::class),
                self::resourceLink(__('Reviews'), __('Open the full review feed.'), ReviewResource::class),
                self::resourceLink(__('Risk Alerts'), __('Review risky or urgent customer feedback.'), ReviewRiskAlertResource::class),
                self::resourceLink(__('Staff Tasks'), __('Track assigned follow-up work.'), ReputationTaskResource::class),
                self::resourceLink(__('Locations'), __('Review weak locations and profile readiness.'), LocationResource::class),
                self::resourceLink(__('Reports'), __('Open weekly HQ reporting.'), WeeklyReportResource::class),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function reviewsSections(): array
    {
        return self::filterSections([
            self::section(__('Reviews'), __('Manage reviews, risks, reportable content, and AI reply drafts.'), [
                self::resourceLink(__('All Reviews'), __('Browse the synced Google review feed.'), ReviewResource::class),
                self::resourceLink(__('Needs Reply'), __('Use the review filters to focus on unanswered reviews.'), ReviewResource::class),
                self::resourceLink(__('AI Drafts'), __('Review and copy AI-assisted reply drafts. Greplio does not post automatically.'), ReviewReplyDraftResource::class),
                self::resourceLink(__('Risk Alerts'), __('Open reviews that may need fast attention.'), ReviewRiskAlertResource::class),
                self::resourceLink(__('Reportable Reviews'), __('Check low-rating reviews for possible Google policy reporting.'), ReviewReportabilityAnalysisResource::class),
                self::resourceLink(__('Sources'), __('Google-first source and profile status live with Locations & Profiles.'), BusinessProfileSnapshotResource::class),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function reviewGrowthSections(): array
    {
        return self::filterSections([
            self::section(__('Review Growth'), __('Get more honest Google reviews with QR assets and safe request workflows.'), [
                self::resourceLink(__('QR Assets'), __('Create printable scan-to-review assets for each location.'), ReviewRequestAssetResource::class),
                self::resourceLink(__('Review Requests'), __('Manage safe review request campaigns.'), ReviewRequestCampaignResource::class),
                self::resourceLink(__('Templates'), __('Edit reusable request wording.'), ReviewRequestTemplateResource::class),
                self::resourceLink(__('Recipients'), __('Manage people imported or added to request workflows.'), ReviewRequestRecipientResource::class),
                self::resourceLink(__('Sending Settings'), __('Configure compliant request sending settings.'), ReviewRequestSendingSettingResource::class),
                self::disabledLink(__('Performance'), __('Performance cards will move here in Phase 2 after the module page gains real metrics.')),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function locationsProfilesSections(): array
    {
        return self::filterSections([
            self::section(__('Locations & Profiles'), __('Manage locations, Google profile health, SEO suggestions, and growth plans.'), [
                self::resourceLink(__('Locations'), __('Manage monitored offices, clinics, stores, properties, or branches.'), LocationResource::class),
                self::resourceLink(__('Google Profiles'), __('Review customer-safe Google profile data for each monitored location.'), BusinessProfileSnapshotResource::class),
                self::resourceLink(__('Profile Health'), __('Check profile readiness and waiting sync states.'), BusinessProfileSnapshotResource::class),
                self::resourceLink(__('SEO Suggestions'), __('Review advisory local SEO suggestions before publishing anything.'), LocationSeoSuggestionResource::class),
                self::resourceLink(__('SEO Opportunities'), __('Review upcoming local and seasonal opportunities.'), LocationSeoEventOpportunityResource::class),
                self::resourceLink(__('Growth Plans'), __('Track approved location-specific growth context.'), LocationGrowthPlanResource::class),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function actionsSections(): array
    {
        return self::filterSections([
            self::section(__('Actions'), __('Track staff tasks, alerts, and notification activity.'), [
                self::resourceLink(__('Staff Tasks'), __('Assign and complete reputation follow-up work.'), ReputationTaskResource::class),
                self::resourceLink(__('Alerts'), __('Review Greplio alerts that need attention.'), GreplioAlertResource::class),
                self::resourceLink(__('Notifications'), __('See customer-safe notification delivery activity.'), AlertNotificationDeliveryResource::class),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function reportsSections(): array
    {
        return self::filterSections([
            self::section(__('Reports'), __('Review weekly HQ reports and location performance.'), [
                self::resourceLink(__('HQ Reports'), __('Open generated weekly HQ reports.'), WeeklyReportResource::class),
                self::pageLink(__('Location Scorecards'), __('Open the Command Center location scorecard summary.'), Overview::class),
            ]),
        ]);
    }

    /**
     * @return array<int, array{title: string, description: string, links: array<int, array{label: string, description: string, url: ?string, disabled?: bool}>}>
     */
    public static function settingsSections(): array
    {
        return self::filterSections([
            self::section(__('Team & Access'), __('Manage workspace access, invitations, teams, and roles.'), [
                self::pageLink(__('Users'), __('Manage people who can access this workspace.'), Users::class),
                self::resourceLink(__('Invitations'), __('Invite new workspace members.'), InvitationResource::class),
                self::resourceLink(__('Teams'), __('Group users by team where enabled.'), TeamResource::class),
                self::resourceLink(__('Roles'), __('Manage role permissions where enabled.'), RoleResource::class),
                self::pageLink(__('Workspace Settings'), __('Update tenant-level workspace settings.'), TenantSettings::class),
            ]),
            self::section(__('Greplio Settings'), __('Configure team access, brand voice, AI replies, notifications, billing, and advanced tools.'), [
                self::resourceLink(__('Brand Voice'), __('Set tone, approved phrases, and wording to avoid.'), BrandVoiceSettingResource::class),
                self::resourceLink(__('AI Replies'), __('Configure how Greplio drafts review responses.'), AiReplySettingResource::class),
                self::resourceLink(__('Industry Setup'), __('Choose business defaults for templates, risks, tasks, and wording.'), IndustryOnboardingSettingResource::class),
                self::resourceLink(__('Notification Preferences'), __('Configure who receives alerts and where they go.'), AlertNotificationPreferenceResource::class),
                self::pageLink(__('Help'), __('Read how Greplio works.'), GreplioDocumentation::class),
            ]),
            self::section(__('Billing'), __('Manage SaaSykit billing pages where your plan and permissions allow them.'), [
                self::resourceLink(__('Subscriptions'), __('View subscription details and plan actions.'), SubscriptionResource::class),
                self::resourceLink(__('Orders'), __('View order history.'), OrderResource::class),
                self::resourceLink(__('Payments'), __('View payment history and invoices.'), TransactionResource::class),
            ]),
            self::section(__('Advanced'), __('Admin/debug-only tools for sync history and monitoring internals.'), [
                self::advancedResourceLink(__('Advanced Monitoring Settings'), __('Admin/debug monitoring controls.'), LocationMonitoringSettingResource::class),
                self::advancedResourceLink(__('Review Syncs'), __('Review sync run history.'), ReviewSyncRunResource::class),
                self::advancedResourceLink(__('Profile Syncs'), __('Google profile sync run history.'), BusinessProfileSyncRunResource::class),
                self::advancedResourceLink(__('Business Profile Snapshots'), __('Internal Business Profile snapshot records.'), BusinessProfileSnapshotResource::class),
            ]),
        ]);
    }

    private static function section(string $title, string $description, array $links): array
    {
        return [
            'title' => $title,
            'description' => $description,
            'links' => $links,
        ];
    }

    private static function pageLink(string $label, string $description, string $page): ?array
    {
        if (! self::safeCanAccess($page)) {
            return null;
        }

        return self::link($label, $description, $page::getUrl());
    }

    private static function resourceLink(string $label, string $description, string $resource): ?array
    {
        if (! self::safeCanAccess($resource)) {
            return null;
        }

        return self::link($label, $description, $resource::getUrl('index'));
    }

    private static function advancedResourceLink(string $label, string $description, string $resource): ?array
    {
        if (! self::canViewAdvanced() || ! self::safeCanAccess($resource)) {
            return null;
        }

        return self::link($label, $description, $resource::getUrl('index'));
    }

    private static function disabledLink(string $label, string $description): array
    {
        return self::link($label, $description, null, true);
    }

    private static function link(string $label, string $description, ?string $url, bool $disabled = false): array
    {
        return [
            'label' => $label,
            'description' => $description,
            'url' => $url,
            'disabled' => $disabled,
        ];
    }

    private static function safeCanAccess(string $pageOrResource): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        try {
            return (bool) $pageOrResource::canAccess();
        } catch (Throwable) {
            return false;
        }
    }

    private static function canViewAdvanced(): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            || filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }

    private static function filterSections(array $sections): array
    {
        return collect($sections)
            ->map(function (array $section): array {
                $section['links'] = collect($section['links'])->filter()->values()->all();

                return $section;
            })
            ->filter(fn (array $section): bool => $section['links'] !== [])
            ->values()
            ->all();
    }
}
