<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\File;

class DesignSystemTest extends FeatureTest
{
    public function test_customer_and_admin_panels_share_one_brand_palette(): void
    {
        $expected = Color::hex((string) config('app.brand_color'));

        foreach (['admin', 'dashboard'] as $panel) {
            $this->assertSame(
                $expected,
                Filament::getPanel($panel)->getColors()['primary'],
                "{$panel} panel must use the shared Greplio brand palette.",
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
}
