<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\File;

class DesignSystemTest extends FeatureTest
{
    public function test_customer_and_admin_panels_share_one_brand_palette(): void
    {
        $expected = config('app.brand_palette');

        foreach (['admin', 'dashboard'] as $panel) {
            $this->assertSame(
                $expected,
                Filament::getPanel($panel)->getColors()['primary'],
                "{$panel} panel must use the shared Greplio brand palette.",
            );
        }

        $this->assertSame('#00c9b5', config('app.brand_color'));
        $this->assertSame('#00c9b5', $expected[500]);
    }

    public function test_primary_text_and_button_colours_meet_aa_contrast(): void
    {
        $palette = config('app.brand_palette');

        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio($palette[950], $palette[500]),
            'Dark text on the turquoise primary button must meet WCAG AA.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio($palette[700], '#ffffff'),
            'Primary links must meet WCAG AA on light surfaces.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio($palette[300], '#111827'),
            'Primary links must meet WCAG AA on dark surfaces.',
        );
    }

    public function test_shared_css_palette_matches_the_panel_palette(): void
    {
        $css = File::get(resource_path('css/colors.css'));

        foreach (config('app.brand_palette') as $shade => $colour) {
            $this->assertStringContainsString("--color-primary-{$shade}: {$colour};", $css);
        }
    }

    public function test_primary_button_styles_use_dark_text_in_light_and_dark_modes(): void
    {
        $button = File::get(resource_path('views/components/button-link/primary.blade.php'));
        $panelTheme = File::get(resource_path('css/greplio-ui.css'));

        $this->assertStringContainsString('text-primary-950', $button);
        $this->assertStringContainsString('dark:text-primary-950', $button);
        $this->assertStringContainsString('.fi-btn.fi-color-primary', $panelTheme);
        $this->assertStringContainsString('dark:text-primary-950', $panelTheme);
    }

    public function test_legacy_purple_branding_is_absent_from_application_views(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/#(?:6f27e5|a855f7|a655f7)\b|deep-purple|text-fuchsia|bg-fuchsia/i',
                File::get($file->getPathname()),
                'Legacy purple branding found in '.$file->getRelativePathname().'.',
            );
        }
    }

    public function test_feature_templates_do_not_hardcode_colours(): void
    {
        foreach (File::allFiles(resource_path('views/filament')) as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/#[0-9a-fA-F]{6}\b/',
                File::get($file->getPathname()),
                'Hardcoded colour found in '.$file->getRelativePathname().'; use shared theme tokens.',
            );
        }
    }

    public function test_shared_semantic_ui_roles_are_defined(): void
    {
        $css = File::get(resource_path('css/greplio-ui.css'));

        foreach ([
            'greplio-onboarding-page',
            'greplio-display-title',
            'greplio-lead',
            'greplio-body',
            'greplio-supporting',
            'greplio-field-label',
            'greplio-field-help',
            'greplio-field-error',
            'greplio-form-actions',
            'greplio-success-note',
        ] as $role) {
            $this->assertStringContainsString('.'.$role, $css);
        }
    }

    public function test_welcome_uses_semantic_roles_instead_of_page_specific_typography(): void
    {
        $view = File::get(resource_path('views/filament/dashboard/pages/welcome.blade.php'));

        $this->assertStringContainsString('greplio-display-title', $view);
        $this->assertStringContainsString('greplio-lead', $view);
        $this->assertStringContainsString('greplio-body', $view);
        $this->assertStringNotContainsString('text-3xl', $view);
        $this->assertStringNotContainsString('sm:text-4xl', $view);
    }

    public function test_critical_location_actions_use_meaningful_icons(): void
    {
        $welcome = File::get(resource_path('views/filament/dashboard/pages/welcome.blade.php'));
        $connect = File::get(resource_path('views/filament/dashboard/pages/onboarding/connect-google-business.blade.php'));
        $access = File::get(resource_path('views/filament/dashboard/pages/manage-location-access.blade.php'));

        foreach ([
            'heroicon-o-plus',
            'heroicon-o-link',
            'heroicon-o-arrow-path',
            'heroicon-o-user-group',
            'heroicon-o-trash',
            'heroicon-o-link-slash',
        ] as $icon) {
            $this->assertStringContainsString($icon, $welcome);
        }

        $this->assertStringContainsString('heroicon-o-link-slash', $connect);
        $this->assertStringContainsString('heroicon-o-arrow-path', $connect);
        $this->assertStringContainsString('heroicon-o-check', $access);
        $this->assertStringContainsString('heroicon-o-trash', $access);
    }
}
