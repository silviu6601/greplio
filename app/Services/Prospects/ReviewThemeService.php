<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Themes in the retrieved review texts. The model only groups and words what
 * customers wrote; every theme must cite retrieved reviews, and counts,
 * ratings and excerpts are verified in code.
 */
class ReviewThemeService
{
    public const PROMPT_VERSION = 4;

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $aiBudgets,
        private readonly PromptRegistryService $prompts,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $sample
     * @return array<string, mixed>
     */
    public function analyze(array $sample, string $category): array
    {
        $reviews = [];

        foreach (array_slice($sample, 0, 50) as $index => $row) {
            $text = trim((string) ($row['text'] ?? ''));

            if ($text !== '') {
                $reviews['r'.($index + 1)] = ['rating' => $row['rating'] ?? null, 'date' => $row['date'] ?? null, 'text' => mb_substr($text, 0, 700)];
            }
        }

        $base = ['reviews_retrieved' => count($sample), 'reviews_with_text' => count($reviews), 'themes' => [], 'recommendations' => []];
        $feature = AiBrainFeature::query()->where('key', 'reputation')->first();
        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'review_theme_extraction') : null;

        if ($reviews === [] || $feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return [...$base, 'status' => $reviews === [] ? 'no_review_text' : 'unavailable'];
        }

        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            return [...$base, 'status' => 'unavailable'];
        }
        $provider = $task->provider;
        $model = $task->model;
        $reservation = null;
        $parts = $this->prompts->composeParts($prompt, [
            'category' => $category,
            'reviews_json' => json_encode($reviews, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        try {
            $reservation = $this->aiBudgets->reserveOperation(
                $feature,
                'review_theme_extraction',
                $provider,
                is_string($model) ? $model : null,
                8000,
                projectedInputTokens: 12000,
                operationCap: (float) config('services.reputation.review_theme_ai_cost_limit_usd', 0.05),
            );
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                [
                    'instructions' => $parts['system'],
                    'prompt' => $parts['user'],
                ],
                ['schema' => $this->schema(), 'schema_name' => 'review_theme_extraction', 'max_output_tokens' => $task->tokens(8000), 'reasoning_effort' => $task->effort('low'), 'timeout' => 120],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return [...$base, 'status' => 'unavailable'];
        }

        return [
            ...$base,
            'status' => 'available',
            ...$this->verified((array) $result->structured, $reviews),
            'model' => $result->model,
            'prompt_version' => $prompt->version,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cost_usd' => $result->estimatedCost,
        ];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, array<string, mixed>>  $reviews
     * @return array{themes: array<int, array<string, mixed>>, recommendations: array<int, array<string, string>>}
     */
    public function verified(array $output, array $reviews): array
    {
        $themes = collect((array) ($output['themes'] ?? []))
            ->map(function (mixed $theme) use ($reviews): ?array {
                $ids = array_values(array_unique(array_filter(
                    array_map('strval', (array) ($theme['review_ids'] ?? [])),
                    fn (string $id): bool => isset($reviews[$id]),
                )));
                $label = trim((string) ($theme['theme'] ?? ''));

                if ($label === '' || $ids === [] || ! in_array($theme['sentiment'] ?? null, ['positive', 'complaint'], true)) {
                    return null;
                }

                $excerptId = (string) ($theme['excerpt_id'] ?? '');
                $excerpt = trim((string) ($theme['excerpt'] ?? ''));
                $quoted = $excerpt !== '' && in_array($excerptId, $ids, true) && str_contains($reviews[$excerptId]['text'], $excerpt);
                $ratings = array_filter(array_map(fn (string $id): mixed => $reviews[$id]['rating'], $ids), 'is_numeric');

                return [
                    'sentiment' => $theme['sentiment'],
                    'theme' => $label,
                    'mentions' => count($ids),
                    // The supporting observations; counts and dates come from these.
                    'review_refs' => array_map(fn (string $id): array => [
                        'id' => $id,
                        'date' => $reviews[$id]['date'],
                        'fingerprint' => substr(hash('sha256', $reviews[$id]['date'].'|'.$reviews[$id]['text']), 0, 16),
                    ], $ids),
                    'recurring' => count($ids) >= 2,
                    'average_rating' => $ratings === [] ? null : round(array_sum($ratings) / count($ratings), 1),
                    'latest_date' => max(array_map(fn (string $id): string => (string) $reviews[$id]['date'], $ids)) ?: null,
                    'excerpt' => $quoted ? $excerpt : null,
                    'excerpt_english' => $quoted ? trim((string) ($theme['excerpt_english'] ?? '')) : null,
                ];
            })
            ->filter()
            ->sortByDesc('mentions')
            ->values()
            ->all();
        $known = array_column($themes, 'theme');
        $evidence = [];

        foreach ($themes as $theme) {
            $evidence[$theme['theme']] = implode(' ', array_map(fn (array $ref): string => (string) $reviews[$ref['id']]['text'], $theme['review_refs']));
        }

        return [
            'themes' => $themes,
            'recommendations' => collect((array) ($output['recommendations'] ?? []))
                ->map(fn (mixed $row): array => ['action' => trim((string) ($row['action'] ?? '')), 'theme' => trim((string) ($row['theme'] ?? ''))])
                ->filter(fn (array $row): bool => $row['action'] !== '' && in_array($row['theme'], $known, true)
                    && ! $this->inventsPhysicalFault($row['action'], $evidence[$row['theme']]))
                ->take(4)
                ->values()
                ->all(),
        ];
    }

    /**
     * Advice about heating, light or the building is only allowed when a
     * supporting review names such a thing. A "cold atmosphere" does not.
     */
    private function inventsPhysicalFault(string $action, string $evidence): bool
    {
        return preg_match(self::PHYSICAL_ADVICE, $action) === 1 && preg_match(self::PHYSICAL_EVIDENCE, $evidence) !== 1;
    }

    private const PHYSICAL_ADVICE = '/heating|heater|lighting|lights\b|ventilation|air.?condition|temperature|insulation|layout|renovat|redecorat|interior design/iu';

    private const PHYSICAL_EVIDENCE = '/heating|heater|freezing|too (?:hot|cold) inside|lighting|too dark|ventilation|air.?condition|temperature|renovat|c[aă]ldur|[iî]nc[aă]lz|\bfrig\b|lumin|[iî]ntuneric|aerisi|ventila|temperatur|renova|amenaj/iu';

    private const RESPONSIBLE_SERVICE = '/refus|won\'?t serve|stop(?:s|ped)? serving|not (?:be )?serv(?:e|ed)|no longer serve|nu (?:te |mai |te mai )?serve|intoxicat|id check|prescription|unsafe|safety/iu';

    private const ALLEGATION = '/slot|gambl|illegal|unlicensed|fraud|scam|theft|stole|drugs|violence|smok/iu';

    private const ASSUMED_SERVICE_MODEL = '/(?:that )?(?:orders? (?:are|is) (?:taken|placed|made)|(?:customers|guests) (?:should )?order) at the (?:bar|counter)/iu';

    private const TOPICS = [
        // Different aspects of a visit never contradict each other.
        'tables' => '/tabl|clear(?:ing)?\b/i',
        'waiting' => '/wait|slow|queue|speed/i',
        'staff_attitude' => '/friendly|welcoming staff|rude|attitude|unprofessional|polite|kind/i',
        'atmosphere' => '/atmosphere|ambien|cosy|cozy|unwelcoming|welcoming place/i',
        'price' => '/price|expensive|cheap|value/i',
        'drinks and food' => '/beer|drink|food|coffee|menu|selection|taste/i',
        'cleanliness' => '/clean|toilet|restroom|dirty|hygien/i',
        'entertainment' => '/music|event|party|entertainment/i',
    ];

    /**
     * Deterministic judgement about age, contradiction and safety, applied to
     * fresh and retained theme analyses alike.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function judge(array $result, Carbon $asOf): array
    {
        $themes = collect((array) ($result['themes'] ?? []))->map(function (array $theme) use ($asOf): array {
            $text = (string) ($theme['theme'] ?? '').' '.(string) ($theme['excerpt'] ?? '').' '.(string) ($theme['excerpt_english'] ?? '');
            $date = filled($theme['latest_date'] ?? null) ? Carbon::parse($theme['latest_date']) : null;

            return [
                ...$theme,
                'topic' => collect(self::TOPICS)->search(fn (string $pattern): bool => preg_match($pattern, (string) ($theme['theme'] ?? '')) === 1) ?: null,
                'age_months' => $date === null ? null : (int) abs($date->diffInMonths($asOf)),
                'safeguard' => ($theme['sentiment'] ?? '') === 'complaint' && preg_match(self::RESPONSIBLE_SERVICE, $text) === 1,
            ];
        });
        $themes = $themes->map(function (array $theme) use ($themes): array {
            $opposite = $themes->filter(fn (array $other): bool => $theme['topic'] !== null && $other['topic'] === $theme['topic'] && $other['sentiment'] !== $theme['sentiment']);
            $newer = $opposite->filter(fn (array $other): bool => (string) $other['latest_date'] > (string) $theme['latest_date'])->sortByDesc('latest_date')->first();
            $year = filled($theme['latest_date'] ?? null) ? Carbon::parse($theme['latest_date'])->format('Y') : null;
            $old = ($theme['age_months'] ?? 0) > 12;

            $allegation = ($theme['sentiment'] ?? '') === 'complaint' && preg_match(self::ALLEGATION, (string) ($theme['theme'] ?? '')) === 1;
            $theme['note'] = match (true) {
                $allegation => 'A customer’s allegation'.($year === null ? '' : ' from '.$year).'. I have not verified it, and it says nothing certain about your business today.',
                $theme['safeguard'] => 'Declining further service can be the right decision; this review does not show it was wrong.',
                $newer !== null => 'Customers differ on this: newer feedback ('.Carbon::parse($newer['latest_date'])->format('M Y').') says the opposite. This is too little to call a trend.',
                $old && $theme['sentiment'] === 'complaint' => 'Older feedback ('.$year.'). Check whether it still happens before changing anything.',
                ($theme['age_months'] ?? 0) > 24 => 'Last mentioned in '.$year.'; do not assume it is still true or still offered.',
                default => null,
            };

            return $theme;
        });

        $byName = $themes->keyBy('theme');
        $recommendations = collect((array) ($result['recommendations'] ?? []))
            ->map(function (array $row) use ($byName): ?array {
                $theme = $byName->get($row['theme'] ?? '');

                if ($theme === null) {
                    return null;
                }

                if ($theme['safeguard']) {
                    return [...$row, 'action' => 'One review cannot show whether declining service was right. If staff ever stop serving someone, agree how they explain it calmly and respectfully.'];
                }

                $age = (int) ($theme['age_months'] ?? 0);

                if (preg_match(self::ASSUMED_SERVICE_MODEL, (string) $row['action']) === 1) {
                    $row['action'] = 'First confirm whether you serve at the tables or customers order at the bar. '.preg_replace([self::ASSUMED_SERVICE_MODEL, '/,? so (?:that )?(?:nobody|no one|guests (?:do not|don’t)) [^.]*(?:table service|wait)[^.]*/iu'], ['how ordering works', ''], (string) $row['action']);
                }

                if (($theme['mentions'] ?? 0) < 2 && $age > 24) {
                    return null;
                }

                $action = lcfirst((string) $row['action']);

                return match (true) {
                    $age > 12 => [...$row, 'action' => 'Check whether this still happens (last mentioned '.Carbon::parse($theme['latest_date'])->format('M Y').'). If it does, '.$action],
                    ($theme['mentions'] ?? 0) < 2 => [...$row, 'action' => 'One customer raised this, so confirm it first; then '.$action],
                    default => $row,
                };
            })
            ->filter()
            ->values()
            ->all();

        return [...$result, 'themes' => $themes->values()->all(), 'recommendations' => $recommendations];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'required' => ['themes', 'recommendations'],
            'additionalProperties' => false,
            'properties' => [
                'themes' => ['type' => 'array', 'maxItems' => 10, 'items' => [
                    'type' => 'object',
                    'required' => ['sentiment', 'theme', 'review_ids', 'excerpt_id', 'excerpt', 'excerpt_english'],
                    'additionalProperties' => false,
                    'properties' => [
                        'sentiment' => ['type' => 'string', 'enum' => ['positive', 'complaint']],
                        'theme' => $string,
                        'review_ids' => ['type' => 'array', 'items' => $string],
                        'excerpt_id' => $string,
                        'excerpt' => $string,
                        'excerpt_english' => $string,
                    ],
                ]],
                'recommendations' => ['type' => 'array', 'maxItems' => 4, 'items' => [
                    'type' => 'object',
                    'required' => ['action', 'theme'],
                    'additionalProperties' => false,
                    'properties' => ['action' => $string, 'theme' => $string],
                ]],
            ],
        ];
    }
}
