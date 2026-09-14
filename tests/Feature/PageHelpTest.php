<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Support\HasPageHelp;

class PageHelpTest extends FeatureTest
{
    public function test_has_page_help_trait_exists(): void
    {
        $this->assertTrue(trait_exists(HasPageHelp::class));
    }

    public function test_page_help_returns_content_for_known_keys(): void
    {
        $keys = [
            'dashboard', 'locations', 'overview', 'alerts', 'reviews',
            'reportable_reviews', 'risk_alerts', 'qr_review_assets',
            'review_requests', 'location_seo_event_posts', 'location_seo_suggestions', 'reviews_list', 'social_accounts',
            'location_growth_plans', 'staff_tasks', 'notifications',
            'users', 'invitations', 'brand_voice', 'notification_preferences',
            'advanced_monitoring', 'billing', 'setup_greplio', 'how_greplio_works',
            'hq_reports', 'reviews_list',
        ];

        foreach ($keys as $key) {
            $content = HasPageHelp::pageHelpContent($key);
            $this->assertNotEmpty($content, "Help content for '{$key}' must not be empty.");
            $this->assertIsString($content);
        }
    }

    public function test_page_help_content_contains_plain_english_not_technical_labels(): void
    {
        $keys = ['dashboard', 'reviews', 'location_seo_event_posts', 'location_growth_plans'];

        foreach ($keys as $key) {
            $content = HasPageHelp::pageHelpContent($key);

            $forbidden = ['namespace', 'class', 'function', 'method', 'trait', 'interface'];
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsString($word, strip_tags($content), "Help content for '{$key}' should not contain technical term '{$word}'.");
            }
        }
    }

    public function test_help_content_states_no_auto_publishing_where_relevant(): void
    {
        $autoPublishKeys = ['reviews', 'risk_alerts', 'reportable_reviews', 'location_seo_event_posts', 'location_seo_suggestions', 'reviews_list', 'social_accounts'];

        foreach ($autoPublishKeys as $key) {
            $content = HasPageHelp::pageHelpContent($key);
            $text = strip_tags($content);

            $this->assertTrue(
                str_contains(strtolower($text), 'not') || str_contains(strtolower($text), 'never'),
                "Help content for '{$key}' must state Greplio does something NOT automatically."
            );
        }
    }

    public function test_page_help_description_returns_string_or_null(): void
    {
        $desc = HasPageHelp::pageHelpDescription('dashboard');
        $this->assertIsString($desc);
        $this->assertNotEmpty($desc);
    }

    public function test_page_help_unknown_key_returns_default(): void
    {
        $content = HasPageHelp::pageHelpContent('nonexistent_key_xyz');
        $this->assertIsString($content);
        $this->assertNotEmpty($content);
    }

    public function test_dashboard_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Pages/Dashboard.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
        $this->assertStringContainsString("pageHelpKey = 'dashboard'", $source);
    }

    public function test_locations_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/Locations/Pages/ListLocations.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
        $this->assertStringContainsString("pageHelpKey = 'locations'", $source);
    }

    public function test_reviews_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReplyDrafts/Pages/ListReviewReplyDrafts.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_risk_alerts_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ListReviewRiskAlerts.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_seo_event_posts_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoEventPosts/Pages/ListLocationSeoEventPosts.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_seo_suggestions_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_growth_plans_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationGrowthPlans/Pages/ListLocationGrowthPlans.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_brand_voice_page_has_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/BrandVoiceSettings/Pages/ListBrandVoiceSettings.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
    }

    public function test_no_google_write_apis_in_help_trait(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Support/HasPageHelp.php'));
        $forbidden = ['google.*publish', 'mybusiness', 'google_my_business', 'GMB', 'businessProfile.*patch'];
        foreach ($forbidden as $pattern) {
            $this->assertStringNotContainsString($pattern, $source);
        }
    }

    public function test_dashboard_has_inline_help_in_subheading(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Pages/Dashboard.php'));
        $this->assertStringContainsString('subheadingWithHelp', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction()', $source);
    }

    public function test_seo_event_posts_has_inline_help_in_subheading(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoEventPosts/Pages/ListLocationSeoEventPosts.php'));
        $this->assertStringContainsString('subheadingWithHelp', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $source);
    }

    public function test_seo_suggestions_has_inline_help_in_subheading(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));
        $this->assertStringContainsString('subheadingWithHelp', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $source);
    }

    public function test_growth_plans_has_inline_help_in_subheading(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/LocationGrowthPlans/Pages/ListLocationGrowthPlans.php'));
        $this->assertStringContainsString('subheadingWithHelp', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $source);
    }

    public function test_all_help_pages_use_inline_trigger(): void
    {
        // After the modal click fix, the inline help uses a Blade view with Alpine events.
        // The hidden Filament Action is no longer required.
        $pages = [
            'Dashboard' => app_path('Filament/Dashboard/Pages/Dashboard.php'),
            'Overview' => app_path('Filament/Dashboard/Pages/Overview.php'),
            'SetupGreplio' => app_path('Filament/Dashboard/Pages/SetupGreplio.php'),
            'Users' => app_path('Filament/Dashboard/Pages/Users.php'),
            'AdvancedMonitoring' => app_path('Filament/Dashboard/Pages/AdvancedMonitoring.php'),
            'GreplioDocumentation' => app_path('Filament/Dashboard/Pages/GreplioDocumentation.php'),
            'ListLocations' => app_path('Filament/Dashboard/Resources/Locations/Pages/ListLocations.php'),
            'ListReviewReplyDrafts' => app_path('Filament/Dashboard/Resources/ReviewReplyDrafts/Pages/ListReviewReplyDrafts.php'),
            app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php'),
            'ListReviewReportabilityAnalyses' => app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'),
            'ListReviewRiskAlerts' => app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ListReviewRiskAlerts.php'),
            'ListGreplioAlerts' => app_path('Filament/Dashboard/Resources/GreplioAlerts/Pages/ListGreplioAlerts.php'),
            'ListReputationTasks' => app_path('Filament/Dashboard/Resources/ReputationTasks/Pages/ListReputationTasks.php'),
            'ListAlertNotificationDeliveries' => app_path('Filament/Dashboard/Resources/AlertNotificationDeliveries/Pages/ListAlertNotificationDeliveries.php'),
            'ListAlertNotificationPreferences' => app_path('Filament/Dashboard/Resources/AlertNotificationPreferences/Pages/ListAlertNotificationPreferences.php'),
            'ListBrandVoiceSettings' => app_path('Filament/Dashboard/Resources/BrandVoiceSettings/Pages/ListBrandVoiceSettings.php'),
            'ListInvitations' => app_path('Filament/Dashboard/Resources/Invitations/Pages/ListInvitations.php'),
            'ListReviewRequestAssets' => app_path('Filament/Dashboard/Resources/ReviewRequestAssets/Pages/ListReviewRequestAssets.php'),
            'ListReviewRequestCampaigns' => app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/ListReviewRequestCampaigns.php'),
            'ListTransactions' => app_path('Filament/Dashboard/Resources/Transactions/Pages/ListTransactions.php'),
            'ListSubscriptions' => app_path('Filament/Dashboard/Resources/Subscriptions/Pages/ListSubscriptions.php'),
            'ListWeeklyReports' => app_path('Filament/Dashboard/Resources/WeeklyReports/Pages/ListWeeklyReports.php'),
            'ListOrders' => app_path('Filament/Dashboard/Resources/Orders/Pages/ListOrders.php'),
            'ListLocationGrowthPlans' => app_path('Filament/Dashboard/Resources/LocationGrowthPlans/Pages/ListLocationGrowthPlans.php'),
            'ListLocationSeoEventPosts' => app_path('Filament/Dashboard/Resources/LocationSeoEventPosts/Pages/ListLocationSeoEventPosts.php'),
            'ListLocationSeoSuggestions' => app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'),
        ];

        foreach ($pages as $name => $filePath) {
            $source = file_get_contents($filePath);
            // Must not use the visible version in getHeaderActions
            if (str_contains($source, 'function getHeaderActions')) {
                $headerActions = $this->extractMethod($source, 'getHeaderActions');
                $this->assertStringNotContainsString(
                    'getHowItWorksHeaderAction',
                    $headerActions,
                    "{$name} must not use getHowItWorksHeaderAction in getHeaderActions"
                );
                $this->assertStringNotContainsString(
                    'getHowItWorksHiddenAction',
                    $headerActions,
                    "{$name} must not use getHowItWorksHiddenAction in getHeaderActions"
                );
            }
        }
    }

    public function test_no_help_action_in_get_header_widgets(): void
    {
        $pages = [
            app_path('Filament/Dashboard/Resources/LocationSeoEventPosts/Pages/ListLocationSeoEventPosts.php'),
            app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'),
        ];

        foreach ($pages as $filePath) {
            $source = file_get_contents($filePath);
            if (str_contains($source, 'function getHeaderWidgets')) {
                $method = $this->extractMethod($source, 'getHeaderWidgets');
                $this->assertStringNotContainsString('getHowItWorks', $method);
                $this->assertStringNotContainsString('howItWorksAction', $method);
            }
        }
    }

    private function extractMethod(string $source, string $methodName): string
    {
        if (preg_match('/function\s+'.$methodName.'\s*\([^)]*\)[^{]*\{/s', $source, $matches, PREG_OFFSET_CAPTURE)) {
            $start = $matches[0][1] + strlen($matches[0][0]);
            $depth = 1;
            $pos = $start;
            $len = strlen($source);

            while ($depth > 0 && $pos < $len) {
                if ($source[$pos] === '{') {
                    $depth++;
                }
                if ($source[$pos] === '}') {
                    $depth--;
                }
                $pos++;
            }

            return substr($source, $start, $pos - $start - 1);
        }

        return '';
    }

    public function test_inline_help_trigger_uses_blade_view_with_alpine(): void
    {
        // Verify the trigger uses the shared Blade view with Alpine $dispatch for modal
        $source = file_get_contents(app_path('Filament/Dashboard/Support/HasPageHelp.php'));
        $method = $this->extractMethod($source, 'getInlineHelpLink');

        $this->assertStringContainsString('inline-help-trigger', $method);
        $this->assertStringContainsString('view(', $method);
    }

    public function test_inline_help_blade_uses_alpine_open_modal(): void
    {
        $source = file_get_contents(resource_path('views/filament/dashboard/support/inline-help-trigger.blade.php'));
        $this->assertStringContainsString('open-modal', $source);
        $this->assertStringContainsString('page-help-modal', $source);
        $this->assertStringContainsString('x-on:click', $source);
    }

    public function test_inline_help_trigger_uses_theme_primary_styling(): void
    {
        $source = file_get_contents(resource_path('views/filament/dashboard/support/inline-help-trigger.blade.php'));
        // Step 24F — one canonical help treatment: theme primary token, no
        // hardcoded one-off colors.
        // Filament's canonical color utilities map the panel color into
        // --color-* which text-custom-* consumes.
        $this->assertStringContainsString('fi-color-primary', $source);
        $this->assertStringContainsString('text-custom-600', $source);
        $this->assertStringContainsString('dark:text-custom-400', $source);
        $this->assertStringNotContainsString('#2563eb', $source);
        $this->assertStringContainsString('fi-link', $source);
        $this->assertStringContainsString('information-circle', $source);
    }

    public function test_all_help_pages_use_inline_help_in_subheading(): void
    {
        $pages = [
            app_path('Filament/Dashboard/Pages/Dashboard.php'),
            app_path('Filament/Dashboard/Pages/Overview.php'),
            app_path('Filament/Dashboard/Pages/SetupGreplio.php'),
            app_path('Filament/Dashboard/Pages/Users.php'),
            app_path('Filament/Dashboard/Pages/AdvancedMonitoring.php'),
            app_path('Filament/Dashboard/Pages/GreplioDocumentation.php'),
            app_path('Filament/Dashboard/Resources/Locations/Pages/ListLocations.php'),
            app_path('Filament/Dashboard/Resources/ReviewReplyDrafts/Pages/ListReviewReplyDrafts.php'),
            app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php'),
            app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php'),
            app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ListReviewRiskAlerts.php'),
            app_path('Filament/Dashboard/Resources/GreplioAlerts/Pages/ListGreplioAlerts.php'),
            app_path('Filament/Dashboard/Resources/ReputationTasks/Pages/ListReputationTasks.php'),
            app_path('Filament/Dashboard/Resources/AlertNotificationDeliveries/Pages/ListAlertNotificationDeliveries.php'),
            app_path('Filament/Dashboard/Resources/AlertNotificationPreferences/Pages/ListAlertNotificationPreferences.php'),
            app_path('Filament/Dashboard/Resources/BrandVoiceSettings/Pages/ListBrandVoiceSettings.php'),
            app_path('Filament/Dashboard/Resources/Invitations/Pages/ListInvitations.php'),
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/Pages/ListReviewRequestAssets.php'),
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/ListReviewRequestCampaigns.php'),
            app_path('Filament/Dashboard/Resources/Transactions/Pages/ListTransactions.php'),
            app_path('Filament/Dashboard/Resources/Subscriptions/Pages/ListSubscriptions.php'),
            app_path('Filament/Dashboard/Resources/WeeklyReports/Pages/ListWeeklyReports.php'),
            app_path('Filament/Dashboard/Resources/Orders/Pages/ListOrders.php'),
            app_path('Filament/Dashboard/Resources/LocationGrowthPlans/Pages/ListLocationGrowthPlans.php'),
            app_path('Filament/Dashboard/Resources/LocationSeoEventPosts/Pages/ListLocationSeoEventPosts.php'),
            app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'),
        ];

        foreach ($pages as $filePath) {
            $source = file_get_contents($filePath);
            // Every help-enabled page must use inline help in subheading
            $hasInline = str_contains($source, 'getInlineHelpLink') || str_contains($source, 'subheadingWithHelp');
            // Also check that no stale hidden action remains
            $hasStaleHiddenAction = str_contains($source, 'getHowItWorksHiddenAction');
            $this->assertTrue(
                $hasInline,
                basename(dirname(dirname($filePath))).' must use getInlineHelpLink or subheadingWithHelp in getSubheading'
            );
            $this->assertFalse(
                $hasStaleHiddenAction,
                basename(dirname(dirname($filePath))).' must NOT have stale getHowItWorksHiddenAction'
            );
        }
    }

    public function test_hq_reports_specifically_has_inline_help(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/WeeklyReports/Pages/ListWeeklyReports.php'));

        $this->assertStringContainsString('HasPageHelp', $source);
        $this->assertStringContainsString('pageHelpKey', $source);
        $this->assertStringContainsString('hq_reports', $source);
        $subheading = $this->extractMethod($source, 'getSubheading');
        $this->assertStringContainsString('subheadingWithHelp', $subheading, 'HQ Reports subheading must use subheadingWithHelp');
        $this->assertStringNotContainsString('getHowItWorksHiddenAction', $source, 'HQ Reports must NOT have stale hidden action');
    }

    public function test_reviews_list_page_has_inline_help(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php'));
        $this->assertStringContainsString('HasPageHelp', $source);
        $this->assertStringContainsString("pageHelpKey = 'reviews_list'", $source);
        $this->assertStringContainsString('subheadingWithHelp', $source);

        // Verify the subtitle text
        $subheading = $this->extractMethod($source, 'getSubheading');
        $this->assertStringContainsString('Review imported Google reviews', $subheading);

        // Verify it is NOT using the old plain-text return (no subheadingWithHelp)
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $source);
    }

    public function test_reviews_list_help_content_exists(): void
    {
        $content = HasPageHelp::pageHelpContent('reviews_list');
        $this->assertNotEmpty($content);
        $text = strip_tags($content);
        $this->assertStringContainsString('not', strtolower($text));
    }
}
