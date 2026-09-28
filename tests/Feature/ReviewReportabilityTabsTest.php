<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Orders\Pages\ListOrders;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use ReflectionClass;

class ReviewReportabilityTabsTest extends FeatureTest
{
    public function test_reportability_tabs_returns_only_tab_objects(): void
    {
        $source = file_get_contents((new ReflectionClass(ListReviewReportabilityAnalyses::class))->getFileName());

        // getTabs must exist
        $this->assertStringContainsString('function getTabs', $source);

        // getTabs must NOT contain the help action
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $this->extractMethod($source, 'getTabs'));
    }

    public function test_review_reply_drafts_tabs_does_not_contain_help_action(): void
    {
        $source = file_get_contents((new ReflectionClass(ListReviewReplyDrafts::class))->getFileName());

        $this->assertStringContainsString('function getTabs', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $this->extractMethod($source, 'getTabs'));
    }

    public function test_orders_tabs_does_not_contain_help_action(): void
    {
        $source = file_get_contents((new ReflectionClass(ListOrders::class))->getFileName());

        $this->assertStringContainsString('function getTabs', $source);
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $this->extractMethod($source, 'getTabs'));
    }

    public function test_reportability_page_has_inline_help_in_subheading(): void
    {
        $source = file_get_contents((new ReflectionClass(ListReviewReportabilityAnalyses::class))->getFileName());

        $subheading = $this->extractMethod($source, 'getSubheading');
        // The inline help is rendered through the shared HasPageHelp trait; the
        // page appends it with subheadingWithHelp() (which wraps getInlineHelpLink).
        $this->assertStringContainsString('subheadingWithHelp', $subheading);
    }

    public function test_reportability_header_actions_do_not_contain_help_action(): void
    {
        $source = file_get_contents((new ReflectionClass(ListReviewReportabilityAnalyses::class))->getFileName());

        if (str_contains($source, 'function getHeaderActions')) {
            $headerActions = $this->extractMethod($source, 'getHeaderActions');
            $this->assertStringNotContainsString('getHowItWorksHeaderAction', $headerActions);
            $this->assertStringNotContainsString('getHowItWorksHiddenAction', $headerActions);
            $this->assertStringNotContainsString('howItWorksAction', $headerActions);

            return;
        }

        // The page has no header actions at all: help is inline in the
        // subheading, so no legacy "How it works" header action can exist.
        $this->assertStringNotContainsString('getHowItWorksHeaderAction', $source);
        $this->assertStringNotContainsString('getHowItWorksHiddenAction', $source);
    }

    public function test_no_help_action_in_any_dashboard_tabs(): void
    {
        $root = app_path('Filament/Dashboard');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        $badFiles = [];

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            if (! str_contains($content, 'function getTabs')) {
                continue;
            }

            $methodBody = $this->extractMethod($content, 'getTabs');
            if (str_contains($methodBody, 'getHowItWorksHeaderAction') || str_contains($methodBody, 'getHowItWorksHiddenAction') || str_contains($methodBody, 'howItWorksAction') || str_contains($methodBody, 'getInlineHelpLink')) {
                $badFiles[] = $file->getPathname();
            }
        }

        $this->assertEmpty($badFiles, 'Found files with help action inside getTabs: '.implode(', ', $badFiles));
    }

    public function test_no_google_write_apis(): void
    {
        $source = file_get_contents((new ReflectionClass(ListReviewReportabilityAnalyses::class))->getFileName());
        $this->assertStringNotContainsString('google.*publish', $source);
        $this->assertStringNotContainsString('mybusiness', $source);
    }

    /**
     * Extract a method body from PHP source for assertion testing.
     */
    private function extractMethod(string $source, string $methodName): string
    {
        // Find the method declaration and capture until the next method or class end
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
}
