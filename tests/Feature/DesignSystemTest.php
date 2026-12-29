<?php

namespace Tests\Feature;

use App\Providers\Filament\DashboardPanelProvider;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\View\Components\ColorMaps\ButtonComponentColorMap;
use Illuminate\Support\Facades\File;

class DesignSystemTest extends FeatureTest
{
    /** @var array<int, string> */
    private const ORIGINAL_PRIMARY_PALETTE = [
        50 => '#f1e9fc',
        100 => '#d2bcf7',
        200 => '#bd9cf3',
        300 => '#9f6eee',
        400 => '#8c52ea',
        500 => '#6f27e5',
        600 => '#6523d0',
        700 => '#4f1ca3',
        800 => '#3d157e',
        900 => '#2f1060',
        950 => '#1f0a3f',
    ];

    public function test_only_the_customer_dashboard_registers_the_teal_action_palette(): void
    {
        $this->assertSame(
            Color::hex('#6f27e5'),
            Filament::getPanel('admin')->getColors()['primary'],
            'The admin panel must retain the original SaaSykit primary palette.',
        );
        $this->assertSame(
            DashboardPanelProvider::PRIMARY_PALETTE,
            Filament::getPanel('dashboard')->getColors()['primary'],
            'The customer dashboard must register the scoped teal action palette.',
        );

        $this->assertSame('#6f27e5', config('app.brand_color'));
        $this->assertSame('#6f27e5', config('app.email_color_tint'));
    }

    public function test_original_primary_palette_meets_aa_contrast(): void
    {
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio('#ffffff', self::ORIGINAL_PRIMARY_PALETTE[500]),
            'White text on the SaaSykit primary button must meet WCAG AA.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio(self::ORIGINAL_PRIMARY_PALETTE[700], '#ffffff'),
            'Primary links must meet WCAG AA on light surfaces.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio(self::ORIGINAL_PRIMARY_PALETTE[300], '#111827'),
            'Primary links must meet WCAG AA on dark surfaces.',
        );

        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio('#00302d', '#00c9b5'),
            'Dashboard primary button text must meet WCAG AA.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio('#007b70', '#ffffff'),
            'Teal action text must meet WCAG AA on light backgrounds.',
        );
        $this->assertGreaterThanOrEqual(
            4.5,
            Color::calculateContrastRatio('#5cf8e5', '#111827'),
            'Teal action text must meet WCAG AA on dark backgrounds.',
        );
    }

    public function test_original_public_and_panel_colours_come_from_the_same_palette(): void
    {
        $css = File::get(resource_path('css/colors.css'));
        $styles = File::get(resource_path('css/styles.css'));

        foreach (self::ORIGINAL_PRIMARY_PALETTE as $shade => $colour) {
            $this->assertStringContainsString("--color-primary-{$shade}: {$colour};", $css);
        }

        $this->assertStringContainsString('color: var(--color-primary-500);', $styles);
        $this->assertStringNotContainsString('#00c9b5', strtolower($css));
        $this->assertStringNotContainsString('#00302d', strtolower($css));
    }

    public function test_native_filament_button_states_use_the_teal_palette(): void
    {
        $map = ButtonComponentColorMap::make(DashboardPanelProvider::PRIMARY_PALETTE)
            ->minContrastRatio(Color::WCAG_AA_TEXT)
            ->lightBackground(bg: 600, hover: 500)
            ->lightBackground(bg: 400, hover: 300, alternateHover: 500)
            ->darkBackground(bg: 600, hover: 500, alternateHover: 700)
            ->get();

        $this->assertSame(400, $map['bg']);
        $this->assertSame(300, $map['hover:bg']);
        $this->assertSame(600, $map['dark:bg']);
        $this->assertSame(500, $map['dark:hover:bg']);
        $this->assertGreaterThanOrEqual(
            Color::WCAG_AA_TEXT,
            Color::calculateContrastRatio(
                DashboardPanelProvider::PRIMARY_PALETTE[$map['text']],
                DashboardPanelProvider::PRIMARY_PALETTE[$map['bg']],
            ),
        );
        $this->assertGreaterThanOrEqual(
            Color::WCAG_AA_TEXT,
            Color::calculateContrastRatio(
                DashboardPanelProvider::PRIMARY_PALETTE[$map['dark:hover:text']],
                DashboardPanelProvider::PRIMARY_PALETTE[$map['dark:hover:bg']],
            ),
        );
    }

    public function test_dashboard_action_colours_use_native_primary_tokens(): void
    {
        $panelTheme = File::get(resource_path('css/greplio-ui.css'));

        $this->assertStringContainsString('.fi-panel-dashboard .greplio-action-icon', $panelTheme);
        $this->assertStringContainsString('color: var(--primary-700);', $panelTheme);
        $this->assertStringContainsString('color: var(--primary-300);', $panelTheme);
        $this->assertStringContainsString('color: #00302d;', $panelTheme);
        $this->assertStringNotContainsString('--greplio-action-bg', $panelTheme);
        $this->assertStringNotContainsString('--greplio-action-bg-hover', $panelTheme);
        $this->assertDoesNotMatchRegularExpression(
            '/\.fi-panel-dashboard \.fi-btn\.fi-color-primary[^{}]*:hover\s*\{[^}]*background-color/s',
            $panelTheme,
        );
    }

    public function test_greplio_wordmark_logo_and_original_public_button_styles(): void
    {
        $this->assertSame(
            'f20c4c1c6393b23c5c0ea34f0d8a3076b1e5b0438e47c0bf55b39de6d7b7a932',
            hash_file('sha256', public_path('images/logo-dark.png')),
        );

        $button = File::get(resource_path('views/components/button-link/primary.blade.php'));
        $this->assertStringContainsString('text-primary-50 bg-primary-500 hover:bg-primary-600', $button);
        $this->assertStringContainsString('dark:bg-primary-600 dark:hover:bg-primary-700', $button);
    }

    public function test_all_button_labels_use_bold_shared_styling(): void
    {
        $publicButtons = File::get(resource_path('views/components/button-link/default.blade.php'));
        $panelTheme = File::get(resource_path('css/greplio-ui.css'));
        $baseStyles = File::get(resource_path('css/styles.css'));

        $this->assertStringContainsString('button-link', $publicButtons);
        $this->assertStringContainsString('font-bold', $publicButtons);
        $this->assertStringNotContainsString('font-medium', $publicButtons);
        $this->assertMatchesRegularExpression(
            '/\.fi-panel-admin button,\s*\.fi-panel-dashboard button\s*\{\s*@apply font-bold;/s',
            $panelTheme,
        );
        $this->assertMatchesRegularExpression('/button\s*\{\s*font-weight: 700;/s', $baseStyles);
    }

    public function test_custom_turquoise_and_teal_colours_are_absent_from_templates(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $contents = strtolower(File::get($file->getPathname()));

            $this->assertStringNotContainsString(
                '#00c9b5',
                $contents,
                'Custom turquoise found in '.$file->getRelativePathname().'.',
            );
            $this->assertStringNotContainsString(
                '#00302d',
                $contents,
                'Custom teal found in '.$file->getRelativePathname().'.',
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
            'greplio-focused-flow',
            'greplio-flow-actions',
            'greplio-locations-flow',
            'greplio-action-bar',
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

    public function test_focused_onboarding_uses_native_layout_and_vertical_controls(): void
    {
        $layout = File::get(resource_path('views/filament/dashboard/layouts/focused.blade.php'));
        $addLocation = File::get(resource_path('views/filament/dashboard/pages/onboarding/add-location.blade.php'));
        $connect = File::get(resource_path('views/filament/dashboard/pages/onboarding/connect-google-business.blade.php'));
        $choices = File::get(resource_path('views/components/onboarding/google-location-choices.blade.php'));
        $actions = File::get(resource_path('views/components/onboarding/action-bar.blade.php'));
        $panelTheme = File::get(resource_path('css/greplio-ui.css'));

        $this->assertStringContainsString('layout.simple', $layout);
        $this->assertStringContainsString('Width::ThreeExtraLarge', $layout);
        $this->assertStringContainsString('greplio-focused-flow', $addLocation);
        $this->assertStringContainsString('greplio-focused-flow', $connect);
        $this->assertStringNotContainsString('<x-filament::section', $addLocation);
        $this->assertStringNotContainsString('<x-filament::section', $connect);
        // One Connect button per business: no radio selection and no detached confirmation bar.
        $this->assertStringNotContainsString('x-filament::input.radio', $choices);
        $this->assertStringNotContainsString('x-filament::input.select', $choices);
        $this->assertStringContainsString('wire:click="connectChannel(', $choices);
        $this->assertStringContainsString('wire:key="google-business-option-', $choices);
        $this->assertStringContainsString('greplio-card', $choices);
        $this->assertStringContainsString('greplio-item-title', $choices);
        $this->assertStringContainsString('greplio-action-bar', $actions);
        $this->assertStringContainsString('x-onboarding.action-bar', $addLocation);
        $this->assertStringContainsString('x-onboarding.action-bar', $connect);
        $this->assertStringContainsString('env(safe-area-inset-bottom)', $panelTheme);
        $this->assertMatchesRegularExpression('/\.greplio-action-bar\s*\{[^}]*fixed/s', $panelTheme);
        $this->assertStringContainsString('.greplio-business-selection-flow', $panelTheme);
        $this->assertStringContainsString("input[type='radio'].fi-radio-input", $panelTheme);
        $this->assertStringContainsString('var(--primary-600)', $panelTheme);
        $this->assertStringNotContainsString('Step 1 of 2', $addLocation.$connect);
        $this->assertStringNotContainsString('Step 2 of 2', $addLocation.$connect);
    }

    public function test_locations_use_one_primary_action_and_contextual_manage_menu(): void
    {
        // The list is a table: its row actions live in the page class.
        $welcome = File::get(resource_path('views/filament/dashboard/pages/welcome.blade.php')).File::get(app_path('Filament/Dashboard/Pages/Dashboard.php'))
            .File::get(resource_path('views/filament/dashboard/location/partials/connected.blade.php'));

        $this->assertStringContainsString("{{ __('Add business') }}", $welcome);
        $this->assertStringContainsString("{{ __('Connect Google Business Profile') }}", $welcome);
        $this->assertStringContainsString('bundle.social', $welcome);
        $this->assertStringContainsString('mb-3', $welcome);
        $this->assertStringContainsString("__('Manage location :location'", $welcome);
        $this->assertStringContainsString("__('Dismiss connection confirmation')", $welcome);
        $this->assertStringContainsString('x-on:click="visible = false"', $welcome);
        $this->assertStringNotContainsString("{{ __('Locations I manage') }}", $welcome);
        $this->assertStringContainsString('heroicon-o-ellipsis-horizontal', $welcome);
        $this->assertStringContainsString("__('Manage access')", $welcome);
        $this->assertStringContainsString("__('Reconnect Google')", $welcome);
        $this->assertStringContainsString("__('Disconnect Google')", $welcome);
        $this->assertStringContainsString("__('Remove location')", $welcome);
    }

    public function test_welcome_uses_semantic_roles_instead_of_page_specific_typography(): void
    {
        $view = File::get(resource_path('views/filament/dashboard/pages/welcome.blade.php'));

        $this->assertStringContainsString('greplio-page-title', $view);
        $this->assertStringContainsString('greplio-card', $view);
        $this->assertStringContainsString('greplio-body', $view);
        $this->assertStringContainsString('greplio-supporting', $view);
        $this->assertStringNotContainsString('text-3xl', $view);
        $this->assertStringNotContainsString('sm:text-4xl', $view);
    }

    public function test_critical_location_actions_use_meaningful_icons(): void
    {
        $welcome = File::get(resource_path('views/filament/dashboard/pages/welcome.blade.php')).File::get(app_path('Filament/Dashboard/Pages/Dashboard.php'));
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
