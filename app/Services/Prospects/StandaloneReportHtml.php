<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;

/**
 * Self-contained, offline-readable HTML evidence for a public report.
 *
 * The normal report page loads its stylesheet from the web server. For
 * independent review we inline the built CSS and neutralise external links so
 * the artifact renders the same way without network access.
 */
class StandaloneReportHtml
{
    public function render(ProspectReport $report): string
    {
        $html = (string) view('prospects.report', ['report' => $report, 'token' => null])->render();
        $css = $this->inlineCss($html);
        $html = $this->removeExternalAssets($html);
        $html = $this->removeExternalScripts($html);
        $html = $this->injectCss($html, $css);
        $html = $this->neutraliseExternalActions($html);

        return $html;
    }

    private function inlineCss(string $html): string
    {
        preg_match_all('/href="([^"]+\.css)(?:\?[^"]*)?"/', $html, $matches);
        $css = '';
        $base = base_path('public');

        foreach (array_unique($matches[1] ?? []) as $url) {
            if (! str_contains($url, '/build/assets/')) {
                continue;
            }

            $relative = trim((string) parse_url($url, PHP_URL_PATH), '/');
            $path = $base.'/'.$relative;

            if (is_file($path)) {
                $css .= (string) file_get_contents($path);
            }
        }

        return $css;
    }

    private function removeExternalAssets(string $html): string
    {
        $html = (string) preg_replace('/<link[^>]+rel="stylesheet"[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<link[^>]+rel="icon"[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<link[^>]+rel="shortcut icon"[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<link[^>]+rel="preload"[^>]*>/i', '', $html);

        return $html;
    }

    private function removeExternalScripts(string $html): string
    {
        return (string) preg_replace('/<script\b[^>]*\bsrc=("[^"]*"|\'[^\']*\')[^>]*>\s*<\/script>/iu', '', $html);
    }

    private function injectCss(string $html, string $css): string
    {
        $style = '<style data-standalone="true">'.$css.'</style>';

        if (str_contains($html, '</head>')) {
            return (string) str_replace('</head>', $style.PHP_EOL.'</head>', $html);
        }

        return $style.PHP_EOL.$html;
    }

    private function neutraliseExternalActions(string $html): string
    {
        $html = (string) preg_replace('/href="https:\/\/[^"]+"/i', 'href="#"', $html);
        $html = (string) preg_replace('/action="https:\/\/[^"]+"/i', 'action="#" onsubmit="return false"', $html);

        return $html;
    }
}
