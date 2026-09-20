<?php

namespace App\Console\Commands;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentIdeaRepetitionGuard;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityGroundingGuard;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use App\Services\Greplio\ContentIdeas\ContentOpportunityMaterializer;
use App\Services\Greplio\ContentIdeas\ContentOpportunityResult;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Step 29A — shadow Content Strategist run.
 *
 * It asks the configured model (GreplioAiRouter → provider/model from
 * configuration, never hardcoded) what each location should genuinely publish
 * next and stores the answer *only* as inspection files. The customer's active
 * idea pool is never touched, so the strategy can be reviewed before it is
 * promoted.
 *
 * Fingerprint-stable: an unchanged context and prompt version reuse the
 * previous shadow answer instead of paying for it again, and a provider
 * failure keeps the last good shadow answer.
 */
#[Signature('greplio:content-ideas:shadow
    {--tenant-id=2 : Tenant to analyze}
    {--label=greplio-content-ideas-step29a : Artifact directory name}
    {--location-id=* : Analyze only these location ids}
    {--refresh : Force a new paid model run even when the context is unchanged}')]
#[Description('Step 29A — run the shadow Content Strategist and write the inspection artifact.')]
class GreplioContentIdeasShadowCommand extends Command
{
    public function handle(
        ContentOpportunityIntelligenceEngine $engine,
        ContentOpportunityFactsBuilder $facts,
        ContentOpportunityGroundingGuard $grounding,
        ContentOpportunityMaterializer $materializer,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $label = (string) $this->option('label');
        $base = storage_path('app/greplio/content-ideas/'.$label);
        $locationFilter = array_map('intval', Arr::wrap($this->option('location-id')));
        $refresh = (bool) $this->option('refresh');

        foreach (['context', 'prompt', 'vnext', 'analysis'] as $directory) {
            File::ensureDirectoryExists($base.'/'.$directory);
        }

        $state = $this->readState($base);
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($locationFilter !== [], fn ($query) => $query->whereIn('id', $locationFilter))
            ->orderBy('id')
            ->get();

        $run = [
            'ai_calls' => 0,
            'reused_runs' => 0,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'latency_ms' => 0.0,
            'provider_failures' => 0,
            'failures' => [],
        ];

        $analyses = [];

        foreach ($locations as $location) {
            $context = $facts->build($location);
            $key = (string) $location->id;
            $previous = $state['locations'][$key] ?? null;
            $previous = is_array($previous) ? $previous : null;
            $reusable = $previous !== null
                && ($previous['status'] ?? null) === ContentOpportunityResult::STATUS_OK
                && ($previous['prompt_version'] ?? null) === ContentOpportunityIntelligenceEngine::PROMPT_VERSION
                && ($previous['context_fingerprint'] ?? null) === $context['fingerprint'];

            if ($reusable && ! $refresh) {
                $entry = $previous;
                $entry['last_run_reused'] = true;
                $run['reused_runs']++;
            } else {
                $result = $engine->analyze($location, false);
                $entry = $this->entry($location, $context['fingerprint'], $result, $engine->lastRawStructured(), $previous);
                $run[$result->hasFailed() ? 'provider_failures' : 'ai_calls']++;
                $run['input_tokens'] += (int) ($result->meta['input_tokens'] ?? 0);
                $run['output_tokens'] += (int) ($result->meta['output_tokens'] ?? 0);
                $run['latency_ms'] += (float) ($result->meta['latency_ms'] ?? 0);

                if ($result->hasFailed()) {
                    $run['failures'][] = [
                        'location_id' => (int) $location->id,
                        'location' => (string) $location->name,
                        'reason' => (string) ($result->failureReason ?? 'unknown'),
                        'kept_previous_result' => $previous !== null && isset($previous['opportunities']),
                    ];
                }
            }

            $state['locations'][$key] = $entry;
            $analyses[] = [
                'location' => $location,
                'context' => $context,
                'entry' => $entry,
                'opportunities' => is_array($entry['opportunities'] ?? null) ? $entry['opportunities'] : [],
            ];
        }

        $state['prompt_version'] = ContentOpportunityIntelligenceEngine::PROMPT_VERSION;
        $state['generated_at'] = now()->toIso8601String();

        $this->writeContextPackets($base, $analyses);
        $this->writePromptContract($base, $engine);
        $this->writeVnext($base, $analyses);
        $this->writeAnalysis($base, $analyses, $state, $grounding, $materializer);
        $this->writeMetrics($base, $analyses, $run);
        $this->writeState($base, $state);

        $this->line('shadow_dir: '.$base);
        $this->line('ai_calls: '.$run['ai_calls'].' reused: '.$run['reused_runs'].' provider_failures: '.$run['provider_failures']);
        $this->line('opportunities: '.array_sum(array_map(fn (array $analysis): int => count($analysis['opportunities']), $analyses)));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>
     */
    private function entry(
        Location $location,
        string $fingerprint,
        ContentOpportunityResult $result,
        ?array $raw,
        ?array $previous,
    ): array {
        $entry = [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            'status' => $result->status,
            'prompt_version' => (string) ($result->meta['prompt_version'] ?? ContentOpportunityIntelligenceEngine::PROMPT_VERSION),
            'context_fingerprint' => $fingerprint,
            'provider' => $result->meta['provider'] ?? null,
            'model' => $result->meta['model'] ?? null,
            'input_tokens' => $result->meta['input_tokens'] ?? null,
            'output_tokens' => $result->meta['output_tokens'] ?? null,
            'latency_ms' => $result->meta['latency_ms'] ?? null,
            'failure_reason' => $result->failureReason,
            'last_run_at' => now()->toIso8601String(),
            'last_run_reused' => false,
        ];

        if ($result->hasFailed()) {
            /* The last good shadow answer survives a provider failure. */
            $entry['raw'] = $previous['raw'] ?? null;
            $entry['opportunities'] = $previous['opportunities'] ?? [];

            return $entry;
        }

        $entry['raw'] = $raw;
        $entry['opportunities'] = $result->ideas;

        return $entry;
    }

    /**
     * @return array{locations: array<string, mixed>, prompt_version: string, generated_at: string}
     */
    private function readState(string $base): array
    {
        $path = $base.'/vnext/run-state.json';
        $empty = ['locations' => [], 'prompt_version' => '', 'generated_at' => ''];

        if (! File::exists($path)) {
            return $empty;
        }

        $decoded = json_decode((string) File::get($path), true);

        if (! is_array($decoded)) {
            return $empty;
        }

        return [
            'locations' => is_array($decoded['locations'] ?? null) ? $decoded['locations'] : [],
            'prompt_version' => (string) ($decoded['prompt_version'] ?? ''),
            'generated_at' => (string) ($decoded['generated_at'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function writeState(string $base, array $state): void
    {
        File::put($base.'/vnext/run-state.json', $this->pretty($state));
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     */
    private function writeContextPackets(string $base, array $analyses): void
    {
        foreach ($analyses as $analysis) {
            /** @var Location $location */
            $location = $analysis['location'];
            /** @var array<string, mixed> $context */
            $context = $analysis['context'];

            File::put($base.'/context/location-'.$location->id.'-'.Str::slug((string) $location->name).'.json', $this->pretty([
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => $location->city,
                'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
                'context_fingerprint' => $context['fingerprint'],
                'fact_keys' => $context['fact_keys'],
                'warnings' => $context['warnings'],
                'facts' => $context['facts'],
                'sanitized' => 'Verified business signals only: no full review bodies, no provider payloads, no secrets.',
            ]));
        }
    }

    private function writePromptContract(string $base, ContentOpportunityIntelligenceEngine $engine): void
    {
        $contract = $engine->promptForArtifact();

        File::put($base.'/prompt/role.md', implode("\n", [
            '# Exact role',
            '',
            "You are Greplio's Content Strategist.",
            '',
            'Decide what this business should genuinely publish next. Prefer ideas that are',
            'useful, timely, specific, credible and grounded in real business signals. Avoid',
            'generic filler, repetitive social-media ideas, invented offers, invented events,',
            'invented services, empty marketing language and content produced only to fill a',
            'posting calendar. Use only supplied verified context. If there is no strong reason',
            'for an idea, do not invent one.',
            '',
            'Prompt version: `'.$contract['prompt_version'].'`',
            '',
            'Provider routing: '.json_encode($contract['provider_routing'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            '',
        ]));

        File::put($base.'/prompt/prompt.txt', (string) $contract['system']."\n");
        File::put($base.'/prompt/output-schema.json', $this->pretty($contract['output_schema']));
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     */
    private function writeVnext(string $base, array $analyses): void
    {
        $raw = [];
        $parsed = [];
        $markdown = [
            '# vNext content opportunities (shadow)',
            '',
            'Nothing here is customer-visible yet: strategy is reviewed before it becomes the',
            'active pool. Prompt version '.ContentOpportunityIntelligenceEngine::PROMPT_VERSION.'.',
            '',
        ];

        foreach ($analyses as $analysis) {
            /** @var Location $location */
            $location = $analysis['location'];
            /** @var array<string, mixed> $entry */
            $entry = $analysis['entry'];
            /** @var array<int, array<string, mixed>> $opportunities */
            $opportunities = $analysis['opportunities'];

            $raw[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'status' => $entry['status'],
                'provider' => $entry['provider'],
                'model' => $entry['model'],
                'context_fingerprint' => $entry['context_fingerprint'],
                'failure_reason' => $entry['failure_reason'],
                'reused_previous_run' => (bool) ($entry['last_run_reused'] ?? false),
                'raw_structured_output' => $entry['raw'],
            ];

            $parsed[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => (string) $location->city,
                'opportunities' => $opportunities,
            ];

            $markdown[] = '## '.$location->name.' ('.$location->city.')';
            $markdown[] = '';

            if ($opportunities === []) {
                $markdown[] = $entry['status'] === ContentOpportunityResult::STATUS_FAILED
                    ? 'No opportunity stored: the last run failed ('.(string) $entry['failure_reason'].').'
                    : 'No strong opportunity: Greplio deliberately returned nothing rather than filler.';
                $markdown[] = '';

                continue;
            }

            $goodIdea = 0;

            foreach (array_values($opportunities) as $opportunity) {
                $isPostNext = ($opportunity['status'] ?? null) === ContentIdea::STATUS_POST_NEXT;

                if (! $isPostNext) {
                    $goodIdea++;
                }

                $markdown = array_merge($markdown, $this->opportunityMarkdown($opportunity, $isPostNext ? 0 : $goodIdea));
            }
        }

        File::put($base.'/vnext/raw-outputs.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            'locations' => $raw,
        ]));
        File::put($base.'/vnext/parsed-opportunities.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            'locations' => $parsed,
        ]));
        File::put($base.'/vnext/opportunities-by-location.md', implode("\n", $markdown)."\n");
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<int, string>
     */
    private function opportunityMarkdown(array $opportunity, int $index): array
    {
        $label = $index === 0 ? 'POST NEXT' : 'GOOD IDEA '.$index;

        $lines = [
            '### '.$label.' — '.(string) ($opportunity['title'] ?? ''),
            '',
            '- Why now: '.(string) ($opportunity['why_now'] ?? ''),
            '- Content angle: '.(string) ($opportunity['content_angle'] ?? ''),
        ];

        foreach ((array) ($opportunity['key_points'] ?? []) as $point) {
            $lines[] = '  - '.(string) $point;
        }

        $lines[] = '- Suggested visual: '.(string) ($opportunity['suggested_visual'] ?? '—');
        $lines[] = '- Freshness: '.(string) ($opportunity['freshness'] ?? '');

        $evidence = [];

        foreach ((array) ($opportunity['evidence_basis'] ?? []) as $item) {
            $evidence[] = is_array($item)
                ? trim((string) ($item['label'] ?? '').' — '.(string) ($item['detail'] ?? ''), ' —')
                : (string) $item;
        }

        $lines[] = '- Evidence: '.implode(' | ', array_filter($evidence));
        $lines[] = '';

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @param  array<string, mixed>  $state
     */
    private function writeAnalysis(
        string $base,
        array $analyses,
        array $state,
        ContentOpportunityGroundingGuard $grounding,
        ContentOpportunityMaterializer $materializer,
    ): void {
        $groundingLines = [
            '# Grounding audit',
            '',
            'Rule-based review aid over the shadow opportunities. A rule fires only when an idea',
            'mentions a claim type that the verified context cannot support.',
            '',
        ];
        $unsupportedTotal = 0;
        $findingTotal = 0;

        $repetitionLines = [
            '# Repetition audit',
            '',
            'Shadow opportunities against recent published content, used/dismissed ideas,',
            'retired ideas and the idea pool the customer sees today.',
            '',
        ];
        $exactTotal = 0;
        $semanticTotal = 0;
        $collisionTotal = 0;

        $comparisonLines = [
            '# Current vs vNext',
            '',
            'What the customer sees today (current active pool) against what the shadow',
            'strategist would publish next. Nothing is written to the customer pool.',
            '',
        ];

        foreach ($analyses as $analysis) {
            /** @var Location $location */
            $location = $analysis['location'];
            /** @var array<int, array<string, mixed>> $opportunities */
            $opportunities = $analysis['opportunities'];

            $groundingResult = $grounding->evaluate($opportunities, (array) $analysis['context']['facts']);
            $groundingLines[] = '## '.$location->name.' — unsupported findings: '.$groundingResult['summary']['unsupported_facts'];
            $unsupportedTotal += (int) $groundingResult['summary']['unsupported_facts'];
            $findingTotal += (int) $groundingResult['summary']['findings'];

            foreach ($groundingResult['findings'] as $finding) {
                $groundingLines[] = '- ['.$finding['verdict'].'] '.$finding['title'].' — rule `'.$finding['rule'].'` matched "'.$finding['matched'].'"';
            }

            if ($groundingResult['findings'] === []) {
                $groundingLines[] = '- No claim-type matches.';
            }

            $groundingLines[] = '';

            $repetition = $this->repetitionAudit($location, $opportunities, $materializer);
            $exactTotal += $repetition['exact_duplicates'];
            $semanticTotal += $repetition['semantic_duplicates'];
            $collisionTotal += count($repetition['recent_topic_collisions']);
            $repetitionLines[] = '## '.$location->name
                .' — exact '.$repetition['exact_duplicates']
                .' · semantic '.$repetition['semantic_duplicates']
                .' · recent collisions '.count($repetition['recent_topic_collisions']);
            $repetitionLines[] = '';
            $repetitionLines[] = 'Recent content avoided: '.(count($repetition['recent_topics']) > 0
                ? implode(' | ', array_slice($repetition['recent_topics'], 0, 6))
                : 'nothing recent');

            foreach ($repetition['recent_topic_collisions'] as $collision) {
                $repetitionLines[] = '- Collision: "'.$collision['idea'].'" ~ "'.$collision['topic'].'"';
            }

            $repetitionLines[] = '';

            $current = ContentIdea::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->orderByRaw("case status when 'post_next' then 0 when 'good_idea' then 1 else 2 end")
                ->get();

            $currentKeys = $current->whereIn('status', ContentIdea::ACTIVE_STATUSES)->pluck('idea_key')->map(fn (mixed $key): string => (string) $key)->all();
            $vnextKeys = array_map(fn (array $idea): string => (string) ($idea['idea_key'] ?? ''), $opportunities);

            $comparisonLines[] = '## '.$location->name;
            $comparisonLines[] = '';
            $comparisonLines[] = 'Current pool:';

            foreach ($current->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $comparisonLines[] = '- '.$idea->statusLabel().' — '.$idea->title;
            }

            $comparisonLines[] = '';
            $comparisonLines[] = 'Shadow vNext:';

            foreach ($opportunities as $opportunity) {
                $comparisonLines[] = '- '.(($opportunity['status'] ?? null) === ContentIdea::STATUS_POST_NEXT ? 'Post next' : 'Good idea')
                    .' — '.(string) ($opportunity['title'] ?? '');
            }

            $comparisonLines[] = '';
            $comparisonLines[] = 'Kept idea keys: '.(implode(', ', array_intersect($currentKeys, $vnextKeys)) ?: 'none');
            $comparisonLines[] = 'Only in the current pool: '.(implode(', ', array_diff($currentKeys, $vnextKeys)) ?: 'none');
            $comparisonLines[] = 'Only in vNext: '.(implode(', ', array_diff($vnextKeys, $currentKeys)) ?: 'none');
            $comparisonLines[] = '';
        }

        $groundingLines[] = 'Totals: '.$findingTotal.' rule findings · '.$unsupportedTotal.' unsupported.';
        $groundingLines[] = '';
        File::put($base.'/analysis/grounding-audit.md', implode("\n", $groundingLines)."\n");

        $repetitionLines[] = 'Totals: exact duplicates '.$exactTotal
            .' · semantic duplicates '.$semanticTotal
            .' · recent topic collisions '.$collisionTotal.'.';
        $repetitionLines[] = '';
        File::put($base.'/analysis/repetition-audit.md', implode("\n", $repetitionLines)."\n");

        $comparisonLines[] = 'Prompt version: '.ContentOpportunityIntelligenceEngine::PROMPT_VERSION
            .' · shadow run: '.(string) ($state['generated_at'] ?? '');
        $comparisonLines[] = '';
        File::put($base.'/analysis/current-vs-vnext.md', implode("\n", $comparisonLines)."\n");

        File::put($base.'/analysis/lifecycle-post-linkage-audit.md', $this->lifecycleAudit());
        File::put($base.'/analysis/proposed-kiss-ux-contract.md', $this->kissContract());
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array{exact_duplicates: int, semantic_duplicates: int, recent_topics: array<int, string>, recent_topic_collisions: array<int, array<string, string>>}
     */
    private function repetitionAudit(Location $location, array $opportunities, ContentOpportunityMaterializer $materializer): array
    {
        $guard = new ContentIdeaRepetitionGuard;
        $titles = array_map(fn (array $idea): string => (string) ($idea['title'] ?? ''), $opportunities);
        $exact = 0;
        $semantic = 0;

        foreach ($titles as $index => $title) {
            foreach (array_slice($titles, $index + 1) as $other) {
                if (mb_strtolower(trim($title)) === mb_strtolower(trim($other))) {
                    $exact++;

                    continue;
                }

                if ($this->similarity($guard, $title, $other) >= ContentIdeaRepetitionGuard::SIMILARITY_THRESHOLD) {
                    $semantic++;
                }
            }
        }

        $recent = $materializer->recentTopics($location);
        $history = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', [ContentIdea::STATUS_RETIRED, ContentIdea::STATUS_POST_NEXT, ContentIdea::STATUS_GOOD_IDEA])
            ->orderByDesc('updated_at')
            ->limit(30)
            ->pluck('title')
            ->map(fn (mixed $title): string => (string) $title)
            ->all();

        $collisions = [];

        foreach ($titles as $title) {
            foreach (array_merge($recent, $history) as $prior) {
                if ($prior !== '' && $guard->isRepeat($title, [$prior])) {
                    $collisions[] = ['idea' => $title, 'topic' => $prior];
                }
            }
        }

        return [
            'exact_duplicates' => $exact,
            'semantic_duplicates' => $semantic,
            'recent_topics' => array_values(array_unique(array_merge($recent, $history))),
            'recent_topic_collisions' => $collisions,
        ];
    }

    private function similarity(ContentIdeaRepetitionGuard $guard, string $left, string $right): float
    {
        $leftTokens = $guard->tokens($left);
        $rightTokens = $guard->tokens($right);

        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }

        return count(array_intersect($leftTokens, $rightTokens)) / max(1, min(count($leftTokens), count($rightTokens)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @param  array<string, mixed>  $run
     */
    private function writeMetrics(string $base, array $analyses, array $run): void
    {
        $states = array_map(fn (array $analysis): array => (array) $analysis['entry'], $analyses);
        $opportunities = array_merge(...array_map(fn (array $analysis): array => (array) $analysis['opportunities'], $analyses));
        $producingRuns = array_values(array_filter(
            $states,
            fn (array $entry): bool => ($entry['status'] ?? null) === ContentOpportunityResult::STATUS_OK,
        ));
        $inputTokens = (int) array_sum(array_map(fn (array $entry): int => (int) ($entry['input_tokens'] ?? 0), $producingRuns));
        $outputTokens = (int) array_sum(array_map(fn (array $entry): int => (int) ($entry['output_tokens'] ?? 0), $producingRuns));
        $latencyTotal = round((float) array_sum(array_map(fn (array $entry): float => (float) ($entry['latency_ms'] ?? 0), $producingRuns)), 1);
        $inputPrice = config('services.greplio.ai_manager.tasks.content_opportunity.input_price_per_1m');
        $outputPrice = config('services.greplio.ai_manager.tasks.content_opportunity.output_price_per_1m');
        $cost = (is_numeric($inputPrice) && is_numeric($outputPrice))
            ? round(((float) $inputTokens / 1000000) * (float) $inputPrice + ((float) $outputTokens / 1000000) * (float) $outputPrice, 6)
            : null;
        $unlabeledTitles = array_values(array_map(
            fn (array $idea): string => (string) ($idea['title'] ?? ''),
            array_filter($opportunities, fn (array $idea): bool => $this->evidenceLabels([$idea]) === []),
        ));
        $educationOnlyTitles = array_values(array_map(
            fn (array $idea): string => (string) ($idea['title'] ?? ''),
            array_filter($opportunities, fn (array $idea): bool => $this->isEducationOnly($idea)),
        ));

        $perLocation = array_map(fn (array $analysis): array => [
            'location_id' => (int) $analysis['location']->id,
            'location' => (string) $analysis['location']->name,
            'opportunities' => count($analysis['opportunities']),
            'post_next' => count(array_filter($analysis['opportunities'], fn (array $idea): bool => ($idea['status'] ?? null) === ContentIdea::STATUS_POST_NEXT)),
            'good_ideas' => count(array_filter($analysis['opportunities'], fn (array $idea): bool => ($idea['status'] ?? null) === ContentIdea::STATUS_GOOD_IDEA)),
            'time_sensitive' => count(array_filter($analysis['opportunities'], fn (array $idea): bool => ($idea['freshness'] ?? null) === ContentIdea::FRESHNESS_TIME_SENSITIVE)),
            'evergreen' => count(array_filter($analysis['opportunities'], fn (array $idea): bool => ($idea['freshness'] ?? null) === ContentIdea::FRESHNESS_EVERGREEN)),
            'evidence_labels' => $this->evidenceLabels($analysis['opportunities']),
        ], $analyses);

        $aiCalls = (int) $run['ai_calls'];

        File::put($base.'/vnext/metrics.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            'provider' => $states[0]['provider'] ?? null,
            'model' => $states[0]['model'] ?? null,
            'locations_analyzed' => count($analyses),
            'vnext_opportunities' => count($opportunities),
            'post_next_count' => count(array_filter($opportunities, fn (array $idea): bool => ($idea['status'] ?? null) === ContentIdea::STATUS_POST_NEXT)),
            'good_idea_count' => count(array_filter($opportunities, fn (array $idea): bool => ($idea['status'] ?? null) === ContentIdea::STATUS_GOOD_IDEA)),
            'time_sensitive' => count(array_filter($opportunities, fn (array $idea): bool => ($idea['freshness'] ?? null) === ContentIdea::FRESHNESS_TIME_SENSITIVE)),
            'evergreen' => count(array_filter($opportunities, fn (array $idea): bool => ($idea['freshness'] ?? null) === ContentIdea::FRESHNESS_EVERGREEN)),
            'generic_ideas' => count($unlabeledTitles),
            'generic_idea_titles' => $unlabeledTitles,
            'generic_ideas_note' => 'Ideas that reach the customer with no evidence basis at all. Anything with a plain-language basis is not counted as generic.',
            'category_education_only' => count($educationOnlyTitles),
            'category_education_only_titles' => $educationOnlyTitles,
            'category_education_only_note' => 'Honest category education (Evergreen education / Seasonal opportunity) with no business signal: useful for a business whose reviews and profile are thin, and reviewed as such rather than treated as filler marketing.',
            'evidence_source_distribution' => $this->evidenceDistribution($perLocation),
            'ideas_per_location' => $perLocation,
            'ai_calls' => count($producingRuns),
            'ai_calls_this_run' => $aiCalls,
            'reused_runs_without_paid_call' => (int) $run['reused_runs'],
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'tokens_total' => $inputTokens + $outputTokens,
            'tokens_note' => 'Totals of the runs that produced the stored shadow results.',
            'latency_ms_total' => $latencyTotal,
            'latency_ms_average' => $producingRuns !== [] ? round($latencyTotal / count($producingRuns), 1) : 0.0,
            'estimated_cost_usd' => $cost,
            'cost_note' => $cost === null ? 'No content_opportunity price is configured, so cost is not measurable.' : null,
            'provider_failures' => (int) $run['provider_failures'],
            'failures' => $run['failures'],
        ]));
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<int, string>
     */
    private function evidenceLabels(array $opportunities): array
    {
        $labels = [];

        foreach ($opportunities as $opportunity) {
            foreach ((array) ($opportunity['evidence_basis'] ?? []) as $item) {
                $label = is_array($item) ? trim((string) ($item['label'] ?? '')) : trim((string) $item);

                if ($label !== '') {
                    $labels[] = $label;
                }
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param  array<int, array<string, mixed>>  $perLocation
     * @return array<string, int>
     */
    private function evidenceDistribution(array $perLocation): array
    {
        $counts = [];

        foreach ($perLocation as $location) {
            foreach ((array) $location['evidence_labels'] as $label) {
                $counts[(string) $label] = ($counts[(string) $label] ?? 0) + 1;
            }
        }

        arsort($counts);

        return $counts;
    }

    /**
     * An idea leans on nothing but general category education and the calendar:
     * no review theme, no profile fact, no customer-approved source. It is
     * reported for review, not hidden.
     *
     * @param  array<string, mixed>  $idea
     */
    private function isEducationOnly(array $idea): bool
    {
        $labels = $this->evidenceLabels([$idea]);

        if ($labels === []) {
            return false;
        }

        foreach ($labels as $label) {
            if (! in_array($label, ['Evergreen education', 'Seasonal opportunity'], true)) {
                return false;
            }
        }

        return true;
    }

    private function lifecycleAudit(): string
    {
        return implode("\n", [
            '# Lifecycle and post-linkage audit',
            '',
            'Idea states already implemented (`content_ideas.status`):',
            '',
            '- `post_next` — the one idea the customer should publish next.',
            '- `good_idea` — up to two further ideas worth keeping.',
            '- `used` — the customer prepared a post from it (`used_at`, `prepared_as_post_id`).',
            '- `dismissed` — the customer said no (`dismissed_at`, `dismissed_by`, `dismissed_reason`).',
            '- `retired` — Greplio replaced a stale idea; history only, never shown as active.',
            '',
            'Customer-facing wording today: Post next · Good idea · Used · Dismissed.',
            '',
            'Post linkage:',
            '',
            '- `content_ideas.prepared_as_post_id` points at the Google Posts draft (`google_posts`).',
            '- "Prepare post" opens the existing Google Posts create page with `content_idea_id`;',
            '  once the draft exists the idea becomes used and the action becomes "Review draft".',
            '- A used or dismissed idea is never re-proposed by the strategist: the human decision wins.',
            '- An idea that became a post is IDEA_ONLY → DRAFT_PREPARED → USED and stops appearing as',
            '  an unused idea, so the customer is never asked twice.',
            '',
            'Shadow vNext proposal: the simplest useful states are ACTIVE · USED · DISMISSED ·',
            'EXPIRED, with `post_next`/`good_idea` as the customer-facing split of ACTIVE and',
            '`expires_at` derived from freshness (null for EVERGREEN). No new table is needed:',
            '`retired` already covers EXPIRED for time-sensitive ideas Greplio replaced.',
            '',
        ]);
    }

    private function kissContract(): string
    {
        return implode("\n", [
            '# Proposed KISS UX contract (Step 29B — not implemented here)',
            '',
            'Customer mental model:',
            '',
            '- **Content Ideas** — what is worth saying next.',
            '- **Platform generator** — how an idea becomes a Facebook or Google post.',
            '- **Publishing** — review, approve, publish.',
            '',
            'Default table: Location · What to post · Why now · Ready · Action.',
            'Tabs: Post next (default) · More ideas · Used · Dismissed.',
            'Slide-over per idea: What to post · Why this idea · What the post should cover ·',
            'Suggested visual · Based on (plain-language evidence), with Prepare post, Dismiss and',
            'Use later actions.',
            '',
            'Sources stay behind the idea as evidence: the customer never has to understand',
            '"sources" to get value, and internal wording (prompts, providers, scores, source IDs)',
            'never appears in the customer UI.',
            '',
            'Pool size: one Post next plus at most two More ideas per location. Quality over',
            'quantity: a single idea is a valid answer and no idea is a valid answer.',
            '',
        ]);
    }

    private function pretty(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
