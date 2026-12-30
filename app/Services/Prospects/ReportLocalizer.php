<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Localizes customer-facing audit reports. Fixed template text comes from a
 * reviewed dictionary; deterministic English sentences are translated once by
 * the configured model, validated for unchanged numbers and cached. Anything
 * that cannot be translated safely stays in English.
 */
class ReportLocalizer
{
    private const CACHE_TTL_SECONDS = 7776000;

    /**
     * @var array<string, array<string, string>>
     */
    private array $dictionaries = [];

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    public function translate(string $text, string $market): string
    {
        if ($market !== 'RO' || config('services.prospect_intelligence.report_language', 'en') === 'en') {
            return $text;
        }

        $this->dictionaries['RO'] ??= (array) require base_path('lang/ro/audit_report.php');

        return $this->dictionaries['RO'][$text] ?? $text;
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<string, string> English text => translation (only for translated entries)
     */
    public function translateMany(array $texts, string $market): array
    {
        if ($market !== 'RO' || config('services.prospect_intelligence.report_language', 'en') === 'en') {
            return [];
        }

        $translated = [];
        $missing = [];

        foreach (array_values(array_unique(array_filter($texts, fn ($text): bool => is_string($text) && $this->looksEnglish($text)))) as $text) {
            $known = $this->translate($text, $market);

            if ($known !== $text) {
                $translated[$text] = $known;

                continue;
            }

            $cached = Cache::get($this->cacheKey($text));

            if (is_string($cached) && $cached !== '') {
                $translated[$text] = $cached;
            } else {
                $missing[] = $text;
            }
        }

        foreach (array_chunk($missing, 40) as $chunk) {
            foreach ($this->translateWithModel($chunk) as $english => $romanian) {
                Cache::put($this->cacheKey($english), $romanian, self::CACHE_TTL_SECONDS);
                $translated[$english] = $romanian;
            }
        }

        return $translated;
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<string, string>
     */
    private function translateWithModel(array $texts): array
    {
        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
        $prompt = $feature === null ? null : $this->prompts->activeFor($feature, 'report_translation');

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return [];
        }

        $items = [];

        foreach (array_values($texts) as $index => $text) {
            $items[] = ['id' => $index, 'text' => $text];
        }

        $parts = $this->prompts->composeParts($prompt, [
            'target_language' => 'Romanian',
            'sentences' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            return [];
        }
        $provider = $task->provider;
        $model = $task->model;
        $tokens = 6000;

        try {
            $reservation = $this->aiBudgets->reserve(
                $feature,
                'report_translation',
                $provider,
                is_string($model) ? $model : null,
                $tokens,
                projectedInputTokens: 3000,
                operationCap: 0.05,
            );
        } catch (Throwable) {
            return [];
        }

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => (array) $prompt->output_schema,
                    'schema_name' => 'report_translation',
                    'max_output_tokens' => $task->tokens($tokens),
                    'reasoning_effort' => $task->effort('low'),
                    'timeout' => 60,
                ],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            $this->aiBudgets->settleFailure($reservation, $exception);

            return [];
        }

        $accepted = [];

        foreach ((array) data_get($result->structured, 'translations', []) as $item) {
            $english = $texts[(int) ($item['id'] ?? -1)] ?? null;
            $romanian = trim((string) ($item['text'] ?? ''));

            if ($english !== null && $this->preservesFacts($english, $romanian)) {
                $accepted[$english] = $romanian;
            }
        }

        return $accepted;
    }

    /**
     * A translation is accepted only when it keeps every number and URL of the
     * original and has a plausible length.
     */
    public function preservesFacts(string $english, string $translation): bool
    {
        if ($translation === '' || mb_strlen($translation) > mb_strlen($english) * 2.5 + 20) {
            return false;
        }

        $facts = fn (string $text): array => (static function (string $text): array {
            preg_match_all('/\d+(?:[.,]\d+)*|https?:\/\/\S+/u', $text, $matches);
            sort($matches[0]);

            return $matches[0];
        })($text);

        return $facts($english) === $facts($translation);
    }

    public function looksEnglish(string $text): bool
    {
        if (mb_strlen($text) < 12) {
            return false;
        }

        if (preg_match('/\b(și|pentru|este|sunt|într?|cu|din|care|pe|dar|sau)\b/iu', $text) === 1) {
            return false;
        }

        return str_word_count($text) >= 3
            && preg_match('/\b(the|and|is|are|to|of|for|with|your|this|that|from|can|not|has|have|be|on|in|as|it|you|a)\b/i', $text) === 1;
    }

    private function cacheKey(string $text): string
    {
        return 'report-l10n:ro:'.sha1($text);
    }
}
