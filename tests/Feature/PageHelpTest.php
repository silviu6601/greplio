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
            'review_requests', 'location_seo_event_posts', 'location_seo_suggestions',
            'location_growth_plans', 'staff_tasks', 'notifications',
            'users', 'invitations', 'brand_voice', 'notification_preferences',
            'advanced_monitoring', 'billing', 'setup_greplio', 'how_greplio_works',
            'hq_reports',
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
        $autoPublishKeys = ['reviews', 'risk_alerts', 'reportable_reviews', 'location_seo_event_posts', 'location_seo_suggestions'];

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
}
