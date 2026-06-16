<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Pages\AdvancedHub;
use App\Filament\Dashboard\Pages\BillingHub;
use App\Filament\Dashboard\Pages\Dashboard;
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
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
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
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

use function Filament\Support\original_request;

class DashboardNavigation
{
    /**
     * @return array<int, NavigationGroup>
     */
    public static function hybridGroups(): array
    {
        return self::navigationGroups([
            self::group(__('Command Center'), [
                self::pageItem(__('Command Center'), Dashboard::class, 10),
            ]),
            self::group(__('Reviews'), [
                self::resourceItem(__('All Reviews'), ReviewResource::class, 10),
                self::resourceItem(__('Needs Reply'), ReviewReplyDraftResource::class, 20, [
                    'tableFilters' => [
                        'status' => [
                            'value' => 'needs_approval',
                        ],
                    ],
                ]),
                self::resourceItem(__('AI Drafts'), ReviewReplyDraftResource::class, 30),
                self::resourceItem(__('Reportable Reviews'), ReviewReportabilityAnalysisResource::class, 40),
            ]),
            self::group(__('Alerts & Tasks'), [
                self::resourceItem(__('Alerts'), GreplioAlertResource::class, 10),
                self::resourceItem(__('Risk Alerts'), ReviewRiskAlertResource::class, 20),
                self::resourceItem(__('Staff Tasks'), ReputationTaskResource::class, 30),
                self::resourceItem(__('Notifications'), AlertNotificationDeliveryResource::class, 40),
            ]),
            self::group(__('Review Growth'), [
                self::resourceItem(__('QR Assets'), ReviewRequestAssetResource::class, 10),
                self::resourceItem(__('Review Requests'), ReviewRequestCampaignResource::class, 20),
                self::resourceItem(__('Templates'), ReviewRequestTemplateResource::class, 30),
            ]),
            self::group(__('Locations'), [
                self::resourceItem(__('All Locations'), LocationResource::class, 10),
                self::resourceItem(__('Google Profiles'), BusinessProfileSnapshotResource::class, 20),
                self::resourceItem(__('SEO Suggestions'), LocationSeoSuggestionResource::class, 30),
                self::resourceItem(__('Growth Plans'), LocationGrowthPlanResource::class, 40),
            ]),
            self::group(__('Reports'), [
                self::resourceItem(__('HQ Reports'), WeeklyReportResource::class, 10),
            ]),
            self::group(__('Team'), [
                self::pageItem(__('Users'), Users::class, 10),
                self::resourceItem(__('Invitations'), InvitationResource::class, 20),
                self::resourceItem(__('Teams'), TeamResource::class, 30),
                self::resourceItem(__('Roles'), RoleResource::class, 40),
            ]),
            self::group(__('Settings'), [
                self::resourceItem(__('Brand Voice'), BrandVoiceSettingResource::class, 10),
                self::resourceItem(__('AI Replies'), AiReplySettingResource::class, 20),
                self::resourceItem(__('Industry Setup'), IndustryOnboardingSettingResource::class, 30),
                self::resourceItem(__('Notification Preferences'), AlertNotificationPreferenceResource::class, 40),
                self::pageItem(__('Billing'), BillingHub::class, 50, visible: self::billing() !== []),
                self::pageItem(__('How Greplio Works'), GreplioDocumentation::class, 60),
                self::pageItem(__('Advanced'), AdvancedHub::class, 70, visible: self::advanced() !== []),
            ]),
        ]);
    }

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
            self::resource(__('QR Assets'), __('Create printable signs and cards for honest reviews.'), ReviewRequestAssetResource::class),
            self::resource(__('Review Requests'), __('Send compliant review request campaigns.'), ReviewRequestCampaignResource::class),
            self::resource(__('Templates'), __('Manage reusable request wording.'), ReviewRequestTemplateResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function locations(): array
    {
        return self::filter([
            self::resource(__('All Locations'), __('Manage monitored locations and assignments.'), LocationResource::class),
            self::resource(__('Google Profiles'), __('Review connected Google profile health and details.'), BusinessProfileSnapshotResource::class),
            self::resource(__('SEO Suggestions'), __('Review profile and local SEO suggestions.'), LocationSeoSuggestionResource::class),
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
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function alertsAndTasks(): array
    {
        return self::filter([
            self::resource(__('Alerts'), __('Review all generated alerts that require attention.'), GreplioAlertResource::class),
            self::resource(__('Risk Alerts'), __('Review urgent reputation risks before they escalate.'), ReviewRiskAlertResource::class),
            self::resource(__('Staff Tasks'), __('Track reputation work assigned to the team.'), ReputationTaskResource::class),
            self::resource(__('Notifications'), __('Audit delivered in-app notifications and unread alerts.'), AlertNotificationDeliveryResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function team(): array
    {
        return self::filter([
            self::page(__('Users'), __('Manage workspace members.'), Users::class),
            self::resource(__('Invitations'), __('Invite team members and assign access.'), InvitationResource::class),
            self::resource(__('Teams'), __('Group members by team when enabled.'), TeamResource::class),
            self::resource(__('Roles'), __('Manage tenant roles when enabled.'), RoleResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function billing(): array
    {
        return self::filter([
            self::resource(__('Orders'), __('Review one-time purchases.'), OrderResource::class),
            self::resource(__('Subscriptions'), __('Manage subscription status and plan changes.'), SubscriptionResource::class),
            self::resource(__('Payments'), __('Review payment transactions.'), TransactionResource::class),
        ]);
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public static function advanced(): array
    {
        if (! self::canViewAdvanced()) {
            return [];
        }

        return self::filter([
            self::resource(__('Advanced Monitoring Settings'), __('Manage monitoring internals for support/debug use.'), LocationMonitoringSettingResource::class),
            self::resource(__('Review Syncs'), __('Inspect review sync history.'), ReviewSyncRunResource::class),
            self::resource(__('Profile Syncs'), __('Inspect Google profile sync history.'), BusinessProfileSyncRunResource::class),
            self::resource(__('Google Profiles'), __('Inspect stored Google profile snapshots.'), BusinessProfileSnapshotResource::class),
            self::resource(__('Notifications'), __('Audit in-app notification delivery.'), AlertNotificationDeliveryResource::class),
            self::resource(__('Alerts'), __('Inspect generated alert records.'), GreplioAlertResource::class),
        ]);
    }

    /**
     * @return array<int, array{title: string, links: array<int, array{label: string, description: string, url: string}>}>
     */
    public static function settings(): array
    {
        $sections = [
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
                'links' => self::billing(),
            ],
            [
                'title' => __('Help'),
                'links' => self::filter([
                    self::page(__('How Greplio Works'), __('Read plain-language operating guidance.'), GreplioDocumentation::class),
                ]),
            ],
        ];

        if (self::advanced() !== []) {
            $sections[] = [
                'title' => __('Advanced'),
                'links' => self::advanced(),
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

    /**
     * @param  array<int, NavigationGroup|null>  $groups
     * @return array<int, NavigationGroup>
     */
    private static function navigationGroups(array $groups): array
    {
        return array_values(array_filter($groups));
    }

    /**
     * @param  array<int, NavigationItem|null>  $items
     */
    private static function group(string $label, array $items): ?NavigationGroup
    {
        $items = self::navigationItems($items);

        if ($items === []) {
            return null;
        }

        return NavigationGroup::make($label)->items($items);
    }

    /**
     * @param  array<int, NavigationItem|null>  $items
     * @return array<int, NavigationItem>
     */
    private static function navigationItems(array $items): array
    {
        return array_values(array_filter($items));
    }

    /**
     * @param  class-string  $resource
     * @param  array<string, mixed>  $query
     */
    private static function resourceItem(string $label, string $resource, int $sort, array $query = []): ?NavigationItem
    {
        if (! $resource::canAccess()) {
            return null;
        }

        $url = $resource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());

        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return NavigationItem::make($label)
            ->icon($resource::getNavigationIcon())
            ->isActiveWhen(fn (): bool => original_request()->routeIs($resource::getNavigationItemActiveRoutePattern()))
            ->badge($resource::getNavigationBadge(), color: $resource::getNavigationBadgeColor())
            ->sort($sort)
            ->url($url);
    }

    /**
     * @param  class-string  $page
     */
    private static function pageItem(string $label, string $page, int $sort, bool $visible = true): ?NavigationItem
    {
        if (! $visible || ! $page::canAccess()) {
            return null;
        }

        return NavigationItem::make($label)
            ->icon($page::getNavigationIcon() ?? Heroicon::OutlinedRectangleStack)
            ->isActiveWhen(fn (): bool => original_request()->routeIs($page::getRouteName()))
            ->sort($sort)
            ->url($page::getUrl([], true, 'dashboard', tenant: Filament::getTenant()));
    }
}
