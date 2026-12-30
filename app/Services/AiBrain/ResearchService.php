<?php

namespace App\Services\AiBrain;

use App\Jobs\RunAiResearchJob;
use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\AiResearchRun;
use App\Models\AiResearchSource;
use App\Models\User;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ResearchService
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $budgets,
        private readonly ControlledWebsiteCollector $pages,
    ) {}

    public function request(
        AiBrainFeature $feature,
        string $trigger = 'manual',
        ?User $requestedBy = null,
        bool $dispatch = true,
    ): AiResearchRun {
        if (! config('services.ai_brain.enabled', true) || ! $feature->research_enabled) {
            throw new AiBrainException('disabled', 'Research is disabled for this intelligence module.');
        }

        if ($feature->research_status === 'paused') {
            throw new AiBrainException('paused', 'Research is paused for this intelligence module.');
        }

        $existing = $feature->researchRuns()
            ->whereIn('status', ['queued', 'running'])
            ->latest()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $this->budgets->assertResearchCanRun($feature);
        $prompt = $this->prompts->activeFor($feature, 'research');

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'No active research prompt is registered for this module.');
        }

        $run = $feature->researchRuns()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'requested_by' => $requestedBy?->getKey(),
            'trigger' => $trigger,
            'status' => 'queued',
        ]);

        if ($dispatch) {
            RunAiResearchJob::dispatch($run->getKey())->onQueue('ai');
        }

        return $run;
    }

    public function execute(AiResearchRun $run): AiResearchRun
    {
        $run->refresh();

        if (! in_array($run->status, ['queued', 'running'], true)) {
            return $run;
        }

        $feature = $run->feature;

        if ($feature === null || $run->prompt === null) {
            throw new AiBrainException('invalid_run', 'Research configuration is incomplete.');
        }

        $lock = Cache::lock('ai-brain-research-execution:'.$feature->getKey(), 600);

        if (! $lock->get()) {
            throw new AiBrainException('overlapping_run', 'Research is already running for this intelligence module.');
        }

        $reservation = null;
        $result = null;

        try {
            $this->budgets->assertResearchCanRun($feature);
            $run->forceFill(['status' => 'running', 'started_at' => now()])->save();
            $feature->forceFill(['research_status' => 'researching'])->save();
            $activeKnowledge = $feature->activeKnowledgeVersion();
            // The model cannot search: it reads the approved source pages fetched here, and may cite only those.
            $sources = $this->readApprovedSources($feature);
            if ($sources === []) {
                throw new AiBrainException('not_grounded', 'None of the approved source pages could be read, so nothing was sent to the model.');
            }
            $promptParts = $this->prompts->composeParts($run->prompt, [
                'feature' => $feature->name,
                'objectives' => implode("\n- ", (array) $feature->research_objectives),
                'approved_sources' => implode("\n", $this->approvedUrls($feature)),
                'current_knowledge' => $activeKnowledge?->content ?? [],
            ], ['sources' => implode("\n\n", array_map(fn (array $source): string => "[{$source['id']}] {$source['url']}\n{$source['title']}\n{$source['text']}", $sources))]);
            $allowedDomains = $this->allowedDomains($feature);
            $task = app(AiTaskResolver::class)->resolve('research', $run->prompt);
            $provider = $task->provider;
            $model = (string) $task->model;
            $fingerprint = hash('sha256', (string) json_encode([
                $run->ai_brain_prompt_id, $provider, $model, $feature->research_objectives,
                $activeKnowledge?->getKey(), array_map(fn (array $source): array => Arr::only($source, ['url', 'text']), $sources),
            ]));
            if ($run->trigger === 'scheduled' && $this->reuseUnchanged($run, $feature, $fingerprint)) {
                return $run->refresh();
            }
            $maxOutputTokens = $task->tokens((int) config('services.ai_brain.research_max_output_tokens', 7000));
            $reservation = $this->budgets->reserve($feature, 'research', $provider, $model, $maxOutputTokens);

            try {
                $result = $this->router->run(
                    $provider,
                    $model,
                    [
                        'instructions' => $promptParts['system'],
                        'prompt' => $promptParts['user'],
                    ],
                    [
                        'schema' => AiBrainSchemas::research(),
                        'schema_name' => 'ai_brain_research',
                        'max_output_tokens' => $maxOutputTokens,
                        'reasoning_effort' => $task->effort((string) config('services.ai_brain.research_reasoning_effort', 'low')),
                        'timeout' => (int) config('services.ai_brain.research_timeout', 300),
                    ],
                );
            } catch (Throwable $exception) {
                $this->budgets->settleFailure($reservation, $exception);

                throw $exception;
            }

            $this->budgets->settleSuccess($reservation, $result);

            $this->budgets->assertResultWithinRunLimit($result->estimatedCost);
            $structured = $result->structured;

            if ($structured === null) {
                throw new AiBrainException('not_grounded', 'Research response was not structured.');
            }

            $citations = $this->verifiedCitations(array_map(fn (array $source): array => Arr::only($source, ['id', 'url', 'title']), $sources), $allowedDomains);

            if ($citations === []) {
                throw new AiBrainException('not_grounded', 'Research response contained no verified citations.');
            }

            $proposed = (array) ($structured['proposed_knowledge'] ?? []);
            $currentPayload = $activeKnowledge?->content ?? [];
            $noChange = (bool) ($structured['no_change'] ?? false)
                || $this->knowledgeHash($currentPayload) === $this->knowledgeHash($proposed);
            $proposed = $this->filterUnsupportedKnowledge($proposed, $citations, $allowedDomains);
            $noChange = $noChange || $this->knowledgeHash($currentPayload) === $this->knowledgeHash($proposed);
            $sourceReferences = $this->sourceReferences($structured, $citations, $allowedDomains);
            $knowledgeReferences = $noChange
                ? []
                : $this->knowledgeSourceReferences($proposed, $citations, $allowedDomains);
            $sourceReferences = $this->mergeSourceReferences($sourceReferences, $knowledgeReferences);

            if ($sourceReferences === [] && $noChange) {
                $sourceReferences = array_map(fn (array $citation): array => [
                    'url' => $citation['url'],
                    'title' => $citation['title'],
                    'finding' => (string) ($structured['summary'] ?? ''),
                    'classification' => 'recommendation',
                    'evidence_strength' => 'moderate',
                    'limitations' => '',
                ], $citations);
            }

            if ($sourceReferences === []) {
                throw new AiBrainException('invalid_evidence', 'Structured findings did not reference verified retrieved sources.');
            }

            $structured['input_fingerprint'] = $fingerprint;

            DB::transaction(function () use ($run, $feature, $result, $structured, $proposed, $sourceReferences, $noChange, $currentPayload, $reservation): void {
                foreach ($sourceReferences as $source) {
                    AiResearchSource::query()->create([
                        'ai_research_run_id' => $run->getKey(),
                        'url' => $source['url'],
                        'title' => $source['title'] ?? null,
                        'domain' => parse_url($source['url'], PHP_URL_HOST),
                        'retrieved_at' => now(),
                        'finding' => $source['finding'] ?? null,
                        'evidence_strength' => $this->normalizeEvidenceStrength((string) ($source['evidence_strength'] ?? '')),
                        'classification' => $this->normalizeClassification((string) ($source['classification'] ?? '')),
                        'applicability' => $source['applicability'] ?? null,
                        'limitations' => $source['limitations'] ?? null,
                        'conflicting' => (bool) ($source['conflicting'] ?? false),
                    ]);
                }

                $run->forceFill([
                    'status' => 'completed',
                    'grounded' => true,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'findings' => $structured,
                    'summary' => (string) ($structured['summary'] ?? ''),
                    'no_change' => $noChange,
                    'source_count' => count($sourceReferences),
                    'search_call_count' => 0,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'estimated_cost' => $result->estimatedCost,
                    'ai_cost_reservation_id' => $reservation->getKey(),
                    'cost_basis' => $reservation->cost_basis,
                    'finished_at' => now(),
                ])->save();

                if (! $noChange) {
                    $knowledge = $this->createKnowledgeDraft($feature, $run, $proposed, $sourceReferences);
                    $this->createProposal($feature, $run, $knowledge, $structured, $currentPayload);
                }

                $feature->forceFill([
                    'research_status' => 'idle',
                    'last_successful_research_at' => now(),
                    'next_research_at' => $this->nextResearchAt($feature),
                ])->save();
            });

            $this->budgets->recordResearch($feature, $result->estimatedCost);
            $this->recordExecution($run, $result->provider, $result->model, 'research', 'success', $result, $sourceReferences, $reservation);
        } catch (Throwable $exception) {
            if ($reservation instanceof AiCostReservation && $reservation->status === 'reserved') {
                $this->budgets->settleFailure($reservation, $exception);
            }

            $run->forceFill([
                'status' => 'failed',
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'ai_cost_reservation_id' => $reservation?->getKey(),
                'cost_basis' => $reservation?->cost_basis ?? 'unavailable',
                'finished_at' => now(),
            ])->save();
            // Without a new date the hourly scheduler would pay for the same failure again.
            $feature->forceFill(['research_status' => 'failed', 'next_research_at' => now()->addDay()])->save();
            $this->recordFailure($run, 'research', $exception, $result, $reservation);
            throw $exception;
        } finally {
            $lock->release();
        }

        return $run->refresh();
    }

    /** Same pages, prompt and knowledge as a completed run: keep that answer and pay nothing. */
    private function reuseUnchanged(AiResearchRun $run, AiBrainFeature $feature, string $fingerprint): bool
    {
        $previous = $feature->researchRuns()
            ->where('status', 'completed')
            ->where('findings->input_fingerprint', $fingerprint)
            ->latest('id')
            ->first();

        if ($previous === null) {
            return false;
        }

        $run->forceFill([
            'status' => 'completed',
            'grounded' => true,
            'findings' => ['input_fingerprint' => $fingerprint, 'reused_run_id' => $previous->getKey()],
            'summary' => 'Approved sources are unchanged, so no AI call was made.',
            'no_change' => true,
            'source_count' => $previous->source_count,
            'estimated_cost' => 0,
            'cost_basis' => 'reused_unchanged_sources',
            'finished_at' => now(),
        ])->save();
        $feature->forceFill([
            'research_status' => 'idle',
            'last_successful_research_at' => now(),
            'next_research_at' => $this->nextResearchAt($feature),
        ])->save();

        return true;
    }

    /**
     * Approved sources are stored as addresses or as entries with a `url`.
     *
     * @return array<int, string>
     */
    private function approvedUrls(AiBrainFeature $feature): array
    {
        return collect((array) $feature->approved_sources)
            ->map(fn (mixed $source): mixed => is_array($source) ? ($source['url'] ?? null) : $source)
            ->filter(fn (mixed $url): bool => is_string($url) && $url !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function allowedDomains(AiBrainFeature $feature): array
    {
        return collect($this->approvedUrls($feature))
            ->map(fn (string $url): ?string => parse_url($url, PHP_URL_HOST))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: string, url: string, title: string, text: string}>
     */
    private function readApprovedSources(AiBrainFeature $feature): array
    {
        $sources = [];
        foreach (array_slice($this->approvedUrls($feature), 0, (int) config('services.ai_brain.max_sources', 10)) as $url) {
            $page = $this->pages->readPage($url, 4_000_000, 8000);
            if ($page !== null) {
                $sources[] = ['id' => 's'.(count($sources) + 1), 'url' => $url, 'title' => (string) $page['title'], 'text' => (string) $page['text']];
            }
        }

        return $sources;
    }

    /**
     * @param  array<int, array{id: string, url: string, title: ?string}>  $citations
     * @param  array<int, string>  $allowedDomains
     * @return array<int, array{id: string, url: string, title: ?string}>
     */
    private function verifiedCitations(array $citations, array $allowedDomains): array
    {
        return collect($citations)
            ->filter(function (array $citation) use ($allowedDomains): bool {
                $host = parse_url($citation['url'], PHP_URL_HOST);

                return filter_var($citation['url'], FILTER_VALIDATE_URL)
                    && is_string($host)
                    && collect($allowedDomains)->contains(fn (string $allowed): bool => $host === $allowed || str_ends_with($host, '.'.$allowed));
            })
            ->unique(fn (array $citation): string => $this->canonicalSourceUrl($citation['url']))
            ->take((int) config('services.ai_brain.max_sources', 10))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $structured
     * @param  array<int, array{id: string, url: string, title: ?string}>  $citations
     * @param  array<int, string>  $allowedDomains
     * @return array<int, array<string, mixed>>
     */
    private function sourceReferences(array $structured, array $citations, array $allowedDomains): array
    {
        $citationById = collect($citations)->keyBy('id');
        $citationByUrl = collect($citations)->keyBy(fn (array $citation): string => $this->canonicalSourceUrl($citation['url']));

        return collect((array) ($structured['findings'] ?? []))
            ->flatMap(function (array $finding) use ($citationById, $citationByUrl, $allowedDomains): array {
                $references = (array) ($finding['source_ids'] ?? $finding['source_urls'] ?? []);
                $valid = [];

                foreach ($references as $reference) {
                    if (! is_string($reference)) {
                        continue;
                    }

                    $citation = $this->resolveCitation($reference, $citationById, $citationByUrl, $allowedDomains);

                    if ($citation !== null) {
                        $valid[] = $this->sourceReference($citation, (string) ($finding['finding'] ?? ''), $finding);
                    }
                }

                return $valid;
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $knowledge
     * @param  array<int, array{id: string, url: string, title: ?string}>  $citations
     * @param  array<int, string>  $allowedDomains
     * @return array<int, array<string, mixed>>
     */
    private function knowledgeSourceReferences(array $knowledge, array $citations, array $allowedDomains): array
    {
        $citationById = collect($citations)->keyBy('id');
        $citationByUrl = collect($citations)->keyBy(fn (array $citation): string => $this->canonicalSourceUrl($citation['url']));
        $references = [];

        foreach ((array) ($knowledge['principles'] ?? []) as $principle) {
            if (! is_array($principle)) {
                continue;
            }

            foreach ((array) ($principle['source_ids'] ?? $principle['source_urls'] ?? []) as $reference) {
                if (! is_string($reference)) {
                    continue;
                }

                $citation = $this->resolveCitation($reference, $citationById, $citationByUrl, $allowedDomains);

                if ($citation === null) {
                    continue;
                }

                $references[$this->canonicalSourceUrl($citation['url'])] = [
                    ...$this->sourceReference($citation, (string) ($principle['statement'] ?? ''), $principle),
                    'finding' => Str::limit((string) ($principle['statement'] ?? ''), 1500, ''),
                ];
            }
        }

        return array_values($references);
    }

    /**
     * Bounded repair: keep proposed knowledge principles that cite at least
     * one verified source and drop the rest, so a single invalid reference
     * never discards otherwise supported research.
     *
     * @param  array<string, mixed>  $knowledge
     * @param  array<int, array{id: string, url: string, title: ?string}>  $citations
     * @param  array<int, string>  $allowedDomains
     * @return array<string, mixed>
     */
    private function filterUnsupportedKnowledge(array $knowledge, array $citations, array $allowedDomains): array
    {
        if (! is_array($knowledge['principles'] ?? null)) {
            return $knowledge;
        }

        $citationById = collect($citations)->keyBy('id');
        $citationByUrl = collect($citations)->keyBy(fn (array $citation): string => $this->canonicalSourceUrl($citation['url']));
        $knowledge['principles'] = array_values(array_filter(
            (array) $knowledge['principles'],
            function (mixed $principle) use ($citationById, $citationByUrl, $allowedDomains): bool {
                if (! is_array($principle)) {
                    return false;
                }

                foreach ((array) ($principle['source_ids'] ?? $principle['source_urls'] ?? []) as $reference) {
                    if (is_string($reference)
                        && $this->resolveCitation($reference, $citationById, $citationByUrl, $allowedDomains) !== null) {
                        return true;
                    }
                }

                return false;
            },
        ));

        return $knowledge;
    }

    /**
     * Resolve a model-supplied source reference against the complete set of
     * citations returned by the live provider search. Source identifiers are
     * resolved in code so the model only ever references an existing,
     * permitted citation; a hallucinated identifier or an out-of-policy domain
     * remains a grounding failure.
     *
     * @param  Collection<string, array{id: string, url: string, title: ?string}>  $citationById
     * @param  Collection<string, array{id: string, url: string, title: ?string}>  $citationByUrl
     * @param  array<int, string>  $allowedDomains
     * @return array{id: string, url: string, title: ?string}|null
     */
    private function resolveCitation(
        string $reference,
        $citationById,
        $citationByUrl,
        array $allowedDomains,
    ): ?array {
        $reference = trim($reference);
        $citation = $citationById->get($reference)
            ?? $citationByUrl->get($this->canonicalSourceUrl($reference));

        if ($citation === null && preg_match('/^s(\d+)$/i', $reference, $matches) === 1) {
            $index = (int) $matches[1] - 1;
            $ordered = $citationById->values();
            $citation = $ordered->get($index);
        }

        if ($citation === null) {
            foreach ($this->extractSourceUrls($reference) as $url) {
                $citation = $citationByUrl->get($this->canonicalSourceUrl($url));

                if ($citation !== null) {
                    break;
                }
            }
        }

        if ($citation === null) {
            return null;
        }

        $host = parse_url($citation['url'], PHP_URL_HOST);
        $allowed = is_string($host) && collect($allowedDomains)->contains(
            fn (string $allowed): bool => $host === $allowed || str_ends_with($host, '.'.$allowed),
        );

        if (! $allowed) {
            throw new AiBrainException('invalid_evidence', 'A research finding referenced a source outside the approved source registry.');
        }

        return $citation;
    }

    /**
     * Providers may surface web-search sources as markdown links or
     * parenthesised annotations rather than the plain identifiers requested by
     * the prompt. Extract any embedded URL candidates so those references can
     * still be resolved against the verified citation registry.
     *
     * @return array<int, string>
     */
    private function extractSourceUrls(string $reference): array
    {
        preg_match_all('/https?:\/\/[^\s()\[\]<>"\'`]+/i', $reference, $matches);

        return array_values(array_unique($matches[0] ?? []));
    }

    /**
     * @param  array{id: string, url: string, title: ?string}  $citation
     * @param  array<string, mixed>  $finding
     * @return array<string, mixed>
     */
    private function sourceReference(array $citation, string $finding, array $source = []): array
    {
        return [
            'source_id' => $citation['id'],
            'url' => $citation['url'],
            'title' => $citation['title'] ?? null,
            'finding' => Str::limit($finding, 1500, ''),
            'classification' => (string) ($source['classification'] ?? 'recommendation'),
            'evidence_strength' => (string) ($source['evidence_strength'] ?? 'moderate'),
            'limitations' => (string) ($source['limitations'] ?? ''),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $references
     * @return array<int, array<string, mixed>>
     */
    private function mergeSourceReferences(array ...$referenceSets): array
    {
        $merged = [];

        foreach (array_merge(...$referenceSets) as $reference) {
            $canonical = $this->canonicalSourceUrl((string) $reference['url']);
            $merged[$canonical] ??= $reference;
        }

        return array_values($merged);
    }

    private function canonicalSourceUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return $url;
        }

        $path = rtrim((string) ($parts['path'] ?? '/'), '/') ?: '/';

        return mb_strtolower((string) ($parts['scheme'] ?? 'https'))
            .'://'.mb_strtolower((string) $parts['host'])
            .$path;
    }

    private function normalizeEvidenceStrength(string $value): string
    {
        $value = mb_strtolower($value);

        return match (true) {
            str_contains($value, 'strong') => 'strong',
            str_contains($value, 'weak'), str_contains($value, 'limited') => 'weak',
            default => 'moderate',
        };
    }

    private function normalizeClassification(string $value): string
    {
        return in_array($value, ['mandatory_policy', 'recommendation', 'hypothesis', 'safety'], true)
            ? $value
            : 'recommendation';
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<int, array<string, mixed>>  $sources
     */
    private function createKnowledgeDraft(AiBrainFeature $feature, AiResearchRun $run, array $content, array $sources): AiKnowledgeVersion
    {
        $version = (int) $feature->knowledgeVersions()->max('version') + 1;

        return $feature->knowledgeVersions()->create([
            'version' => $version,
            'status' => 'draft',
            'title' => (string) ($content['title'] ?? $feature->name.' guidance'),
            'summary' => (string) ($run->summary ?? ''),
            'content' => $content,
            'source_references' => array_values(array_map(
                fn (array $source): array => Arr::only($source, ['url', 'title']),
                $sources,
            )),
            'ai_research_run_id' => $run->getKey(),
            'created_by' => $run->requested_by,
            'checksum' => $this->knowledgeHash($content),
        ]);
    }

    /**
     * @param  array<string, mixed>  $structured
     * @param  array<string, mixed>  $currentKnowledge
     */
    private function createProposal(
        AiBrainFeature $feature,
        AiResearchRun $run,
        AiKnowledgeVersion $knowledge,
        array $structured,
        array $currentKnowledge,
    ): AiImprovementProposal {
        $prompt = $this->prompts->activeFor($feature, 'review_reply_generation');
        $promptDraft = null;
        $addendum = trim((string) ($structured['prompt_addendum'] ?? ''));

        if ($prompt !== null && $addendum !== '') {
            $promptDraft = $this->prompts->createDraft($feature, 'review_reply_generation', [
                'title' => $prompt->title,
                'purpose' => $prompt->purpose,
                'system_template' => trim($prompt->system_template."\n\n".$addendum),
                'user_template' => $prompt->user_template,
                'variables' => $prompt->variables,
                'model_settings' => $prompt->model_settings,
                'output_schema' => $prompt->output_schema,
            ]);
        }

        return $feature->proposals()->create([
            'ai_research_run_id' => $run->getKey(),
            'ai_knowledge_version_id' => $knowledge->getKey(),
            'ai_brain_prompt_id' => $promptDraft?->getKey(),
            'status' => 'proposed',
            'rationale' => (string) ($structured['summary'] ?? ''),
            'proposed_changes' => [
                'knowledge_hash_before' => $this->knowledgeHash($currentKnowledge),
                'knowledge_hash_after' => $knowledge->checksum,
                'prompt_addendum' => $addendum !== '' ? $addendum : null,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function knowledgeHash(array $content): string
    {
        return hash('sha256', json_encode($this->canonicalize($content), JSON_THROW_ON_ERROR));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }

    private function nextResearchAt(AiBrainFeature $feature): Carbon
    {
        return match ($feature->research_schedule) {
            'daily' => now()->addDay(),
            'monthly' => now()->addMonth(),
            default => now()->addWeek(),
        };
    }

    private function recordExecution(
        AiResearchRun $run,
        string $provider,
        string $model,
        string $operation,
        string $status,
        AiProviderResult $result,
        array $sources,
        AiCostReservation $reservation,
    ): void {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $run->ai_brain_feature_id,
            'ai_research_run_id' => $run->getKey(),
            'ai_brain_prompt_id' => $run->ai_brain_prompt_id,
            'ai_knowledge_version_id' => $run->feature?->activeKnowledgeVersion()?->getKey(),
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => $operation,
            'provider' => $provider,
            'model' => $model,
            'status' => $status,
            'input_summary' => ['objective_count' => count((array) $run->feature->research_objectives)],
            'output_summary' => ['summary' => Str::limit((string) $run->summary, 1000, ''), 'no_change' => $run->no_change],
            'source_references' => array_values(array_map(fn (array $source): array => Arr::only($source, ['url', 'title']), $sources)),
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
            'provider_confirmed_cost_usd' => null,
        ]);
    }

    private function recordFailure(
        AiResearchRun $run,
        string $operation,
        Throwable $exception,
        ?AiProviderResult $result,
        ?AiCostReservation $reservation,
    ): void {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $run->ai_brain_feature_id,
            'ai_research_run_id' => $run->getKey(),
            'ai_brain_prompt_id' => $run->ai_brain_prompt_id,
            'operation' => $operation,
            'provider' => app(AiTaskResolver::class)->route('research')->provider,
            'model' => (string) app(AiTaskResolver::class)->route('research')->model,
            'status' => 'failed',
            'ai_cost_reservation_id' => $reservation?->getKey(),
            'input_tokens' => $result?->inputTokens,
            'output_tokens' => $result?->outputTokens,
            'estimated_cost' => $reservation?->estimated_cost_usd,
            'cost_basis' => $reservation?->cost_basis ?? 'unavailable',
            'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
            'error_message' => Str::limit($exception->getMessage(), 1000, ''),
        ]);
    }
}
