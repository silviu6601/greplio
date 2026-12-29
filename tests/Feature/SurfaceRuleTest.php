<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Permanent owner rule (29 December 2026): light neutral page, white content surfaces.
 * See "Surfaces" in docs/ai-gbp-manager/UI-UX-PRINCIPLES.md.
 */
class SurfaceRuleTest extends TestCase
{
    public function test_the_page_and_card_colours_are_defined_once_in_the_shared_styles(): void
    {
        $css = File::get(resource_path('css/greplio-ui.css'));

        $this->assertStringContainsString('background-color: #f7f7f8;', $css);
        $this->assertStringContainsString('@apply rounded-xl border border-gray-200 bg-white', $css);
        $this->assertStringContainsString('greplio-card', File::get(resource_path('views/components/greplio/section.blade.php')));
    }

    public function test_no_dashboard_view_draws_a_box_without_a_background(): void
    {
        $unfilled = [];

        foreach ([resource_path('views/filament/dashboard'), resource_path('views/components/greplio'), resource_path('views/components/onboarding'), resource_path('views/livewire/filament/dashboard')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                preg_match_all('/class="([^"]*)"/', $file->getContents(), $matches);

                foreach ($matches[1] as $classes) {
                    $names = preg_split('/\s+/', $classes) ?: [];
                    $isBox = in_array('border', $names, true) && preg_grep('/^rounded(-(md|lg|xl|2xl))?$/', $names) !== [];

                    if ($isBox && preg_grep('/^(greplio-card|bg-.+)$/', $names) === []) {
                        $unfilled[] = $file->getRelativePathname().': '.$classes;
                    }
                }
            }
        }

        // The ranking grid and prepared text are coloured by a variable or by the form control style.
        $unfilled = array_values(array_filter($unfilled, fn (string $line): bool => ! str_contains($line, '{{ $tone }}') && ! str_contains($line, 'border-gray-300 p-2')));

        $this->assertSame([], $unfilled, 'Use .greplio-card, x-greplio.section or a Filament section.');
    }

    /** Layout and typography rule: one column, shared heading styles. */
    public function test_dashboard_views_keep_one_column_and_the_shared_heading_styles(): void
    {
        $broken = [];

        foreach (File::allFiles(resource_path('views/filament/dashboard')) as $file) {
            $view = $file->getContents();

            if (preg_match('/(md|lg|xl):grid-cols-2/', $view) === 1) {
                $broken[] = $file->getRelativePathname().': side-by-side layout';
            }

            preg_match_all('/<h[23][^>]*class="([^"]*)"/', $view, $headings);

            foreach ($headings[1] as $classes) {
                if (preg_match('/greplio-(section|item)-title|card-title/', $classes) !== 1) {
                    $broken[] = $file->getRelativePathname().': '.$classes;
                }
            }
        }

        $this->assertSame([], $broken);
    }
}
