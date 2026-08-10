<?php

namespace Tests\Feature;

class LocationSeoEventPostSummaryTest extends FeatureTest
{
    public function test_summary_view_renders_without_undefined_variable(): void
    {
        $data = [
            'good_fit' => 3,
            'verify_first' => 2,
            'not_suitable' => 1,
            'outdated' => 0,
            'showing' => 5,
        ];

        $rendered = view('filament.dashboard.location-seo-event-posts.summary', $data)->render();

        $this->assertStringContainsString('>3<', $rendered);
        $this->assertStringContainsString('Good fit', $rendered);
        $this->assertStringContainsString('>2<', $rendered);
        $this->assertStringContainsString('Verify first', $rendered);
        $this->assertStringContainsString('>1<', $rendered);
        $this->assertStringContainsString('Not suitable', $rendered);
        $this->assertStringContainsString('>0<', $rendered);
        $this->assertStringContainsString('Outdated', $rendered);
        $this->assertStringContainsString('>5<', $rendered);
        $this->assertStringContainsString('Showing', $rendered);
    }

    public function test_summary_view_renders_with_zero_counts(): void
    {
        $data = [
            'good_fit' => 0,
            'verify_first' => 0,
            'not_suitable' => 0,
            'outdated' => 0,
            'showing' => 0,
        ];

        $rendered = view('filament.dashboard.location-seo-event-posts.summary', $data)->render();

        $this->assertStringNotContainsString('Undefined variable', $rendered);
        $this->assertStringContainsString('Good fit', $rendered);
        $this->assertStringContainsString('Verify first', $rendered);
        $this->assertStringContainsString('Not suitable', $rendered);
        $this->assertStringContainsString('Outdated', $rendered);
        $this->assertStringContainsString('Showing', $rendered);
    }

    public function test_summary_view_contains_all_five_sections(): void
    {
        $data = [
            'good_fit' => 10,
            'verify_first' => 5,
            'not_suitable' => 3,
            'outdated' => 2,
            'showing' => 15,
        ];

        $rendered = view('filament.dashboard.location-seo-event-posts.summary', $data)->render();

        $sections = [
            'Good fit',
            'Verify first',
            'Not suitable',
            'Outdated',
            'Showing',
        ];

        foreach ($sections as $section) {
            $this->assertStringContainsString($section, $rendered, "Missing summary section: {$section}");
        }

        $this->assertStringContainsString('>10<', $rendered);
        $this->assertStringContainsString('>5<', $rendered);
        $this->assertStringContainsString('>3<', $rendered);
        $this->assertStringContainsString('>2<', $rendered);
        $this->assertStringContainsString('>15<', $rendered);
    }
}
