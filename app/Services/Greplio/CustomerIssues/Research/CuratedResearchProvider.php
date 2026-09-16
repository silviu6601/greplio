<?php

namespace App\Services\Greplio\CustomerIssues\Research;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 26A — curated customer-experience / service-recovery research.
 *
 * Fetches a small, explicitly allow-listed set of trusted pages (never a crawl,
 * never a per-review fetch), keeps a bounded text excerpt for extraction and
 * records a digest so a refresh only produces a new playbook version when the
 * sources actually changed.
 */
class CuratedResearchProvider implements CustomerRecoveryResearchProvider
{
    public function name(): string
    {
        return 'curated_research';
    }

    public function enabled(): bool
    {
        return $this->sources() !== [];
    }

    /**
     * @return array{sources: array<int, array<string, mixed>>, gaps: array<int, string>}
     */
    public function collect(): array
    {
        $sources = [];
        $gaps = [];

        foreach ($this->sources() as $source) {
            $url = (string) ($source['url'] ?? '');
            if ($url === '') {
                continue;
            }

            try {
                $response = Http::accept('text/html')
                    ->withHeaders(['User-Agent' => 'GreplioBot/1.0 (+https://greplio.com)'])
                    ->connectTimeout(5)
                    ->timeout((int) config('services.greplio.customer_recovery.research.fetch_timeout', 20))
                    ->get($url);

                if ($response->failed()) {
                    $gaps[] = 'Research source unavailable ('.$response->status().'): '.$url;

                    continue;
                }

                $text = $this->toText($response->body());

                $sources[] = [
                    'title' => (string) ($source['title'] ?? $url),
                    'url' => $url,
                    'source_type' => (string) ($source['source_type'] ?? 'customer_experience_research'),
                    'published_at' => $source['published_at'] ?? null,
                    'checked_at' => now()->toISOString(),
                    'http_status' => $response->status(),
                    'digest' => hash('sha256', Str::limit($text, 50000, '')),
                    'excerpt' => Str::limit($text, (int) config('services.greplio.customer_recovery.research.max_excerpt_chars', 3000)),
                ];
            } catch (Throwable $exception) {
                $gaps[] = 'Research source failed: '.$url.' ('.$exception::class.')';
            }
        }

        return ['sources' => $sources, 'gaps' => $gaps];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sources(): array
    {
        $sources = config('services.greplio.customer_recovery.research.sources', []);

        return is_array($sources) ? array_values(array_filter($sources, 'is_array')) : [];
    }

    private function toText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
