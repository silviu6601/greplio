<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages\ListMonthlyValueReviews;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Illuminate\Support\Facades\File;

class GreplioUiConsistencyStep24FTest extends FeatureTest
{
    public function test_shared_help_trigger_uses_theme_tokens_only(): void
    {
        $source = File::get(resource_path('views/filament/dashboard/support/inline-help-trigger.blade.php'));

        // Filament's canonical color utilities: fi-color-primary maps the
        // panel color into --color-*, consumed by text-custom-*.
        $this->assertStringContainsString('fi-color-primary', $source);
        $this->assertStringContainsString('text-custom-600', $source);
        $this->assertStringContainsString('dark:text-custom-400', $source);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,6}/', $source);
    }

    public function test_dashboard_page_views_contain_no_hardcoded_hex_colors(): void
    {
        $files = File::allFiles(resource_path('views/filament/dashboard'));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'blade.php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression(
                '/#[0-9a-fA-F]{6}\b/',
                File::get($file->getPathname()),
                $file->getRelativePathname().' must use theme tokens instead of hardcoded hex colors.',
            );
        }
    }

    public function test_help_registry_covers_standard_page_keys(): void
    {
        $keys = [
            'monthly_review',
            'location_groups',
            'trust_activity',
            'setup_go_live',
            'customer_data_sources',
            'review_sources',
            'autonomy',
        ];

        foreach ($keys as $key) {
            $content = HasPageHelp::pageHelpContent($key);
            $this->assertNotEmpty($content, "Help content for '{$key}' must not be empty.");
            $this->assertNotSame(
                HasPageHelp::pageHelpContent('default'),
                $content,
                "Help content for '{$key}' must be a dedicated entry.",
            );
        }
    }

    public function test_staff_schedule_help_describes_notification_timing(): void
    {
        $content = strip_tags(HasPageHelp::pageHelpContent('staff_working_schedules'));

        $this->assertStringContainsString('notification', strtolower($content));
        $this->assertStringNotContainsString('does not yet delay', $content);
    }

    public function test_standard_pages_use_inline_help_in_subheading(): void
    {
        $pages = [
            app_path('Filament/Dashboard/Pages/TrustActivity.php'),
            app_path('Filament/Dashboard/Pages/PlanAndUsage.php'),
            app_path('Filament/Dashboard/Pages/LocationGroups.php'),
            app_path('Filament/Dashboard/Pages/SetupGoLive.php'),
            app_path('Filament/Dashboard/Pages/AutonomySettings.php'),
            app_path('Filament/Dashboard/Resources/CustomerDataConnections/Pages/ListCustomerDataConnections.php'),
            app_path('Filament/Dashboard/Resources/ReputationSourceLocations/Pages/ListReputationSourceLocations.php'),
            app_path('Filament/Dashboard/Resources/MonthlyValueReviews/Pages/ListMonthlyValueReviews.php'),
        ];

        foreach ($pages as $path) {
            $source = File::get($path);
            $this->assertStringContainsString('subheadingWithHelp', $source, basename($path).' must use the shared inline help treatment.');
            $this->assertStringContainsString('HasPageHelp', $source, basename($path).' must use the shared help trait.');
        }
    }

    public function test_page_titles_align_with_navigation_labels(): void
    {
        $this->assertSame(
            CustomerDataConnectionResource::getNavigationLabel(),
            CustomerDataConnectionResource::getPluralModelLabel(),
        );
        $this->assertSame(
            ReputationSourceLocationResource::getNavigationLabel(),
            ReputationSourceLocationResource::getPluralModelLabel(),
        );
        $this->assertSame(
            StaffWorkingScheduleResource::getNavigationLabel(),
            StaffWorkingScheduleResource::getPluralModelLabel(),
        );
        $this->assertSame(
            MonthlyValueReviewResource::getNavigationLabel(),
            (new ListMonthlyValueReviews)->getTitle(),
        );
        $this->assertSame('Your Summary', (new CustomerSummary)->getTitle());
        $this->assertSame('Overview', (new Overview)->getTitle());
    }

    public function test_product_pages_render_within_the_standard_page_wrapper(): void
    {
        $views = [
            'trust-activity',
            'setup-go-live',
            'autonomy-settings',
        ];

        foreach ($views as $view) {
            $source = File::get(resource_path("views/filament/dashboard/pages/{$view}.blade.php"));

            $this->assertStringContainsString(
                '<x-filament-panels::page>',
                $source,
                "{$view} must use the standard Filament page wrapper so it renders the canonical header.",
            );
            $this->assertStringContainsString('</x-filament-panels::page>', $source);
        }
    }
}
