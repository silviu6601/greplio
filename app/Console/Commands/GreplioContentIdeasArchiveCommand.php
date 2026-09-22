<?php

namespace App\Console\Commands;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentIdeaRepetitionGuard;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidance;
use App\Services\Greplio\ContentIdeas\ContentIdeaVisualGuidanceService;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityForensics;
use App\Services\Greplio\ContentIdeas\ContentOpportunityGroundingGuard;
use App\Services\Greplio\ContentIdeas\ContentOpportunityIntelligenceEngine;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 29A — build the Content Ideas step artifact.
 *
 * Read-only: it never calls a provider and never changes customer data. It
 * records the prompt contract, the per-location active ideas, the grounded
 * context summary, the deterministic metrics and a secret scan so a human can
 * review the strategy without opening the database.
 */
#[Signature('greplio:content-ideas:archive
    {--tenant-id=2 : Tenant to snapshot}
    {--label=greplio-content-ideas-step29a : Artifact directory name}
    {--qa-run-dir= : Latest Content Ideas browser QA screenshot directory}
    {--qa-checks= : Browser QA result, for example 24/24}
    {--qa-notes= : Short UI/browser QA summary line}')]
#[Description('Build the read-only Step 29A Content Ideas review artifact.')]
class GreplioContentIdeasArchiveCommand extends Command
{
    /** Canonical artifact label, also used by the authenticated download route. */
    public const ARCHIVE_LABEL = 'greplio-content-ideas-step29a';

    /** Statuses that are history only and must not return as active ideas. */
    private const HISTORY_STATUSES = [ContentIdea::STATUS_USED, ContentIdea::STATUS_DISMISSED, ContentIdea::STATUS_RETIRED];

    public function handle(
        ContentOpportunityIntelligenceEngine $engine,
        ContentOpportunityFactsBuilder $facts,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $label = (string) $this->option('label');
        $base = storage_path('app/greplio/content-ideas/'.$label);
        $production = $base.'/production';

        File::ensureDirectoryExists($production);

        $locations = Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get();
        $ideasByLocation = [];
        $evaluations = [];
        $metrics = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => (int) $tenant->id,
            'locations' => 0,
            'active_ideas' => 0,
            'post_next' => 0,
            'good_ideas' => 0,
            'used' => 0,
            'dismissed' => 0,
            'retired' => 0,
            'prepared_posts' => 0,
            'max_active_per_location' => 0,
        ];

        foreach ($locations as $location) {
            $ideas = ContentIdea::query()
                ->where('location_id', $location->id)
                ->orderByRaw("case status when 'post_next' then 0 when 'good_idea' then 1 when 'used' then 2 when 'dismissed' then 3 else 4 end")
                ->get();

            $active = $ideas->whereIn('status', ContentIdea::ACTIVE_STATUSES);
            $context = $facts->build($location);

            $evaluations[] = [
                'location' => $location,
                'context' => $context,
                'ideas' => $ideas,
            ];

            $metrics['locations']++;
            $metrics['active_ideas'] += $active->count();
            $metrics['post_next'] += $ideas->where('status', ContentIdea::STATUS_POST_NEXT)->count();
            $metrics['good_ideas'] += $ideas->where('status', ContentIdea::STATUS_GOOD_IDEA)->count();
            $metrics['used'] += $ideas->where('status', ContentIdea::STATUS_USED)->count();
            $metrics['dismissed'] += $ideas->where('status', ContentIdea::STATUS_DISMISSED)->count();
            $metrics['retired'] += $ideas->where('status', ContentIdea::STATUS_RETIRED)->count();
            $metrics['prepared_posts'] += $ideas->whereNotNull('prepared_as_post_id')->count();
            $metrics['max_active_per_location'] = max($metrics['max_active_per_location'], $active->count());

            $ideasByLocation[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => $location->city,
                'active' => $active->count(),
                'context_facts_used' => $context['fact_keys'],
                'context_warnings' => $context['warnings'],
                'ideas' => $ideas->map(fn (ContentIdea $idea): array => [
                    'status' => $idea->status,
                    'freshness' => $idea->freshness,
                    'title' => $idea->title,
                    'why_now' => $idea->why_now,
                    'content_angle' => $idea->content_angle,
                    'key_points' => $idea->key_points,
                    'suggested_visual' => $idea->suggested_visual,
                    'evidence_basis' => $idea->evidence_basis,
                    'prepared_as_post_id' => $idea->prepared_as_post_id !== null ? (int) $idea->prepared_as_post_id : null,
                    'provider' => $idea->provider,
                    'model' => $idea->model,
                ])->values()->all(),
            ];
        }

        $duplicates = $this->duplicateAnalysis($evaluations);
        $factChecks = $this->unsupportedFactChecks($evaluations);

        File::put($production.'/ideas.json', $this->pretty($ideasByLocation));
        File::put($production.'/metrics.json', $this->pretty($metrics));
        File::put($production.'/context-packets.json', $this->pretty($this->contextPackets($evaluations)));
        File::put($production.'/recent-content-comparison.json', $this->pretty($this->recentContentComparison($evaluations)));
        File::put($production.'/duplicate-analysis.json', $this->pretty($duplicates));
        File::put($production.'/unsupported-fact-checks.json', $this->pretty($factChecks));
        File::put($production.'/ui-browser-qa.json', $this->pretty($this->browserQaSummary()));
        File::put($production.'/visual-assets.json', $this->pretty($this->visualAssetTruth($evaluations)));
        File::put($base.'/audit.json', $this->pretty($this->architectureAudit()));
        File::put($base.'/prompt.json', $this->pretty($engine->promptForArtifact()));
        File::put($base.'/README.md', $this->readme($tenant, $metrics, $duplicates, $factChecks));
        File::put($base.'/source-manifest.json', $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'git_head' => trim((string) @shell_exec('git rev-parse HEAD')),
            'files' => $this->sourceFiles(),
        ]));

        $this->writeCurrentSection($base, $evaluations, $metrics);

        $forensics = app(ContentOpportunityForensics::class)->build($tenant, $evaluations, $base);
        File::ensureDirectoryExists($base.'/step34a');
        File::put($base.'/step34a/truth-table.json', $this->pretty($forensics['truth_table']));
        File::put($base.'/step34a/truth-table.csv', (string) $forensics['truth_table_csv']);
        File::put($base.'/step34a/stale-analysis.json', $this->pretty($forensics['stale_analysis']));
        File::put($base.'/step34a/google-post-duplication.json', $this->pretty($forensics['google_post_duplication']));
        File::put($base.'/step34a/proposed-content-opportunity-contract.md', (string) $forensics['contract_markdown']);
        File::put($base.'/step34a/before-after-customer-examples.md', (string) $forensics['before_after_markdown']);

        File::ensureDirectoryExists($base.'/step34b');

        foreach ((array) ($forensics['step34b'] ?? []) as $name => $contents) {
            File::put($base.'/step34b/'.$name, (string) $contents);
        }

        $secretScan = $this->secretScan($this->artifactFiles($base));
        File::put($base.'/secret-scan.json', $this->pretty($secretScan));

        File::put($base.'/MANIFEST.json', $this->pretty($this->manifest($base, $metrics, $duplicates, $factChecks)));

        $sums = [];

        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }

            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }

        sort($sums);
        File::put($base.'/SHA256SUMS', implode("\n", $sums)."\n");

        $zipPath = $base.'.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach (File::allFiles($base) as $file) {
                $zip->addFile($file->getPathname(), $label.'/'.str_replace($base.'/', '', $file->getPathname()));
            }

            $zip->close();
        }

        $this->line('artifact_dir: '.$base);
        $this->line('artifact_zip: '.$zipPath);
        $this->line('artifact_sha256: '.hash_file('sha256', $zipPath));
        $this->line('secret_scan: '.($secretScan['passed'] ? 'PASS' : 'FAIL'));
        $this->line('metrics: '.json_encode($metrics, JSON_UNESCAPED_SLASHES));
        $this->line('semantic_duplicates: '.$duplicates['summary']['semantic_duplicates']);
        $this->line('unsupported_facts: '.$factChecks['summary']['unsupported_facts']);

        return self::SUCCESS;
    }

    /**
     * Step 29B.1 — visual asset truth per active idea.
     *
     * Google profile photos and website images are external imagery with
     * unknown reuse rights: they may describe a subject, they are never
     * reported as a reusable asset.
     *
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function visualAssetTruth(array $evaluations): array
    {
        $guidance = app(ContentIdeaVisualGuidanceService::class);
        $counts = [
            ContentIdeaVisualGuidance::ASSET_REUSABLE => 0,
            ContentIdeaVisualGuidance::ASSET_REFERENCE_ONLY => 0,
            ContentIdeaVisualGuidance::ASSET_NONE => 0,
        ];
        $locations = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $ideas = [];

            foreach ($evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $resolved = $guidance->resolve($idea);
                $counts[$resolved->assetState] = ($counts[$resolved->assetState] ?? 0) + 1;
                $ideas[] = [
                    'title' => (string) $idea->title,
                    'status' => (string) $idea->status,
                    'customer_visual_guidance' => $resolved->customerText,
                ] + $resolved->toArray();
            }

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'external_profile_photos' => $guidance->externalPhotoProfile((int) $location->tenant_id, (int) $location->id),
                'ideas' => $ideas,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'note' => 'External profile/website imagery is reference only: ownership is never inferred from a URL or a domain.',
            'counts' => $counts,
            'locations' => $locations,
        ];
    }

    /**
     * The "where we are today" section of the artifact: the customer-facing
     * surfaces, the idea pool the customer actually sees and the system map.
     *
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @param  array<string, mixed>  $metrics
     */
    private function writeCurrentSection(string $base, array $evaluations, array $metrics): void
    {
        $audit = $this->architectureAudit();
        File::ensureDirectoryExists($base.'/current');

        $surfaces = ['# Current customer surfaces and navigation', ''];

        foreach ($audit['current_surfaces'] as $surface) {
            $surfaces[] = '- **'.$surface['surface'].'** — `'.$surface['entry'].'` — '.$surface['role'];
        }

        $surfaces[] = '';
        $surfaces[] = 'Navigation today:';

        foreach ($audit['current_nav_items'] as $item) {
            $surfaces[] = '- '.$item;
        }

        $surfaces[] = '';
        File::put($base.'/current/current-surfaces.md', implode("\n", $surfaces)."\n");

        $map = [
            '# Current system map (content ideas)',
            '',
            'Models:',
        ];

        foreach ($audit['current_models'] as $model) {
            $map[] = '- '.$model;
        }

        $map[] = '';
        $map[] = 'Tables:';

        foreach ($audit['current_tables'] as $table) {
            $map[] = '- '.$table;
        }

        $map[] = '';
        $map[] = 'Generators:';

        foreach ($audit['current_generators'] as $generator) {
            $map[] = '- '.$generator;
        }

        $map[] = '';
        $map[] = 'Data sources:';

        foreach ($audit['current_data_sources'] as $source) {
            $map[] = '- '.$source;
        }

        $map[] = '';
        $map[] = 'Where concepts overlap today:';

        foreach ($audit['current_duplication'] as $overlap) {
            $map[] = '- '.$overlap;
        }

        $map[] = '';
        $map[] = 'Reusable infrastructure kept for vNext:';

        foreach ($audit['reusable'] as $reusable) {
            $map[] = '- '.$reusable;
        }

        $map[] = '';
        $map[] = 'Never shown to customers:';

        foreach ($audit['hidden_from_customers'] as $hidden) {
            $map[] = '- '.$hidden;
        }

        $map[] = '';
        File::put($base.'/current/current-system-map.md', implode("\n", $map)."\n");

        $ideas = ['generated_at' => now()->toIso8601String(), 'metrics' => $metrics, 'locations' => []];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $ideas['locations'][] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => $location->city,
                'ideas' => $evaluation['ideas']->map(fn (ContentIdea $idea): array => [
                    'idea_key' => (string) $idea->idea_key,
                    'status' => (string) $idea->status,
                    'freshness' => $idea->freshness,
                    'title' => (string) $idea->title,
                    'why_now' => (string) $idea->why_now,
                    'prepared_as_post_id' => $idea->prepared_as_post_id !== null ? (int) $idea->prepared_as_post_id : null,
                ])->values()->all(),
            ];
        }

        File::put($base.'/current/current-ideas.json', $this->pretty($ideas));
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $duplicates
     * @param  array<string, mixed>  $factChecks
     * @return array<string, mixed>
     */
    private function manifest(string $base, array $metrics, array $duplicates, array $factChecks): array
    {
        $files = [];

        foreach (File::allFiles($base) as $file) {
            $relative = str_replace($base.'/', '', $file->getPathname());

            if (in_array($relative, ['MANIFEST.json', 'SHA256SUMS'], true)) {
                continue;
            }

            $files[$relative] = [
                'bytes' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getPathname()),
            ];
        }

        ksort($files);

        return [
            'label' => basename($base),
            'generated_at' => now()->toIso8601String(),
            'git_head' => trim((string) @shell_exec('git rev-parse HEAD')),
            'prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            'ai_task' => 'content_opportunity',
            'metrics' => $metrics,
            'duplicates' => $duplicates['summary'],
            'unsupported_facts' => $factChecks['summary'],
            'shadow_run' => $this->shadowRunSummary($base),
            'expected_layout' => [
                'README.md',
                'MANIFEST.json',
                'SHA256SUMS',
                'current/current-surfaces.md',
                'current/current-ideas.json',
                'current/current-system-map.md',
                'context/<one sanitized packet per location>.json',
                'prompt/role.md',
                'prompt/prompt.txt',
                'prompt/output-schema.json',
                'vnext/raw-outputs.json',
                'vnext/parsed-opportunities.json',
                'vnext/opportunities-by-location.md',
                'analysis/grounding-audit.md',
                'analysis/repetition-audit.md',
                'analysis/current-vs-vnext.md',
                'analysis/lifecycle-post-linkage-audit.md',
                'analysis/proposed-kiss-ux-contract.md',
                'step34a/truth-table.json',
                'step34a/truth-table.csv',
                'step34a/stale-analysis.json',
                'step34a/google-post-duplication.json',
                'step34a/proposed-content-opportunity-contract.md',
                'step34a/before-after-customer-examples.md',
            ],
            'files' => $files,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shadowRunSummary(string $base): ?array
    {
        $path = $base.'/vnext/metrics.json';

        if (! File::exists($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Every artifact file the secret scan must cover.
     *
     * @return array<int, string>
     */
    private function artifactFiles(string $base): array
    {
        $paths = [];

        foreach (File::allFiles($base) as $file) {
            $paths[] = $file->getPathname();
        }

        return $paths;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $duplicates
     * @param  array<string, mixed>  $factChecks
     */
    private function readme(Tenant $tenant, array $metrics, array $duplicates, array $factChecks): string
    {
        return implode("\n", [
            '# Step 29A — Content Ideas',
            '',
            'Canonical Content Opportunity Intelligence: one "Post next" idea plus up to two',
            'more good ideas per location, decided by the configured Content Strategist model',
            'and grounded only in verified, customer-approved business signals.',
            '',
            '- Tenant: '.$tenant->name.' (id '.$tenant->id.')',
            '- Prompt version: '.ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            '- Task: content_opportunity (provider/model from services.greplio.ai_manager)',
            '- Locations: '.$metrics['locations'],
            '- Active ideas: '.$metrics['active_ideas'].' (Post next '.$metrics['post_next'].', Good ideas '.$metrics['good_ideas'].')',
            '- History: Used '.$metrics['used'].' · Dismissed '.$metrics['dismissed'].' · Retired '.$metrics['retired'],
            '- Prepared posts linked: '.$metrics['prepared_posts'],
            '- Semantic duplicates: '.$duplicates['summary']['semantic_duplicates'],
            '- Unsupported facts: '.$factChecks['summary']['unsupported_facts'],
            '',
            'Files:',
            '- prompt.json — the exact system prompt and output schema sent to the model.',
            '- audit.json — the architecture audit (surfaces, models, tables, generators,',
            '  data sources, duplication, reusable infrastructure, hidden internals).',
            '- production/ideas.json — every stored idea per location with its plain-language basis.',
            '- production/context-packets.json — the exact verified context packet per location.',
            '- production/recent-content-comparison.json — active ideas against recent posts and history.',
            '- production/duplicate-analysis.json — exact and semantic duplicate detection.',
            '- production/unsupported-fact-checks.json — rule-based check for unsupported claims,',
            '  invented events/offers/staff and fear marketing (rule-based, human review still required).',
            '- production/ui-browser-qa.json — the latest Content Ideas browser QA capture summary.',
            '- production/metrics.json — the deterministic counts above.',
            '- source-manifest.json — git HEAD and the source files that implement the step.',
            '- secret-scan.json — no credentials, keys or tokens are stored in this artifact.',
            '- step34a/truth-table.json + .csv — one forensic row per currently visible idea:',
            '  signal, source object, evidence, preparation state, duplicate/stale verdict and',
            '  supported-vs-generic classification.',
            '- step34a/stale-analysis.json — current vs stored context fingerprint per location',
            '  and whether the pool refresh is scheduled at all.',
            '- step34a/google-post-duplication.json — active ideas that already overlap Google Posts work.',
            '- step34a/proposed-content-opportunity-contract.md — the proposed KISS contract.',
            '- step34a/before-after-customer-examples.md — real rows shown today vs the contract.',
            '- step34a/screenshots/ — the current Content Ideas browser QA screenshots.',
            '',
            'Step 29A forensic layout:',
            '- current/ — where we are today: customer surfaces, the idea pool the customer sees, system map.',
            '- context/ — one sanitized verified context packet per location.',
            '- prompt/ — the exact role, the exact prompt and the structured output schema.',
            '- vnext/ — the shadow Content Strategist run: raw model output, parsed opportunities,',
            '  the same opportunities in plain language, and run metrics (calls, tokens, latency, failures).',
            '- analysis/ — grounding audit, repetition audit, current-vs-vNext comparison,',
            '  lifecycle/post-linkage audit and the proposed KISS UX contract for Step 29B.',
            '- MANIFEST.json — every artifact file with size and SHA-256, plus the shadow run summary.',
            '- SHA256SUMS — checksums of every artifact file except itself.',
            '',
        ]);
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<int, array<string, mixed>>
     */
    private function contextPackets(array $evaluations): array
    {
        $packets = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $context = $evaluation['context'];

            $packets[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'city' => $location->city,
                'fact_fingerprint' => $context['fingerprint'],
                'fact_keys' => $context['fact_keys'],
                'warnings' => $context['warnings'],
                'facts' => $context['facts'],
            ];
        }

        return $packets;
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<int, array<string, mixed>>
     */
    private function recentContentComparison(array $evaluations): array
    {
        $comparison = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $ideas = $evaluation['ideas'];
            $context = $evaluation['context'];

            $recentTopics = $this->recentTopics($context);
            $historyTitles = $ideas
                ->whereIn('status', self::HISTORY_STATUSES)
                ->pluck('title')
                ->map(fn (mixed $title): string => (string) $title)
                ->values()
                ->all();

            $checks = [];

            foreach ($ideas->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $checks[] = [
                    'title' => (string) $idea->title,
                    'repeats_recent_topic' => $this->nearestTopic((string) $idea->title, array_merge($recentTopics, $historyTitles)) !== null,
                    'closest_prior_topic' => $this->nearestTopic((string) $idea->title, array_merge($recentTopics, $historyTitles)),
                ];
            }

            $comparison[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'recent_published_or_prepared_topics' => array_values(array_unique($recentTopics)),
                'used_dismissed_or_retired_topics' => $historyTitles,
                'active_idea_checks' => $checks,
            ];
        }

        return $comparison;
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array{summary: array<string, int|float>, locations: array<int, array<string, mixed>>}
     */
    private function duplicateAnalysis(array $evaluations): array
    {
        $guard = new ContentIdeaRepetitionGuard;
        $locations = [];
        $semanticDuplicates = 0;
        $exactDuplicates = 0;
        $historyRepeats = 0;

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $ideas = $evaluation['ideas'];
            $active = $ideas->whereIn('status', ContentIdea::ACTIVE_STATUSES)->values();
            $titles = $active->pluck('title')->map(fn (mixed $title): string => (string) $title)->all();

            $exact = [];
            $semantic = [];

            foreach ($titles as $index => $title) {
                foreach (array_slice($titles, $index + 1) as $other) {
                    if (mb_strtolower(trim($title)) === mb_strtolower(trim($other))) {
                        $exact[] = ['a' => $title, 'b' => $other];

                        continue;
                    }

                    $similarity = $this->similarity($title, $other);

                    if ($similarity >= ContentIdeaRepetitionGuard::SIMILARITY_THRESHOLD) {
                        $semantic[] = ['a' => $title, 'b' => $other, 'similarity' => round($similarity, 3)];
                    }
                }
            }

            $historyTitles = $ideas
                ->whereIn('status', self::HISTORY_STATUSES)
                ->pluck('title')
                ->map(fn (mixed $title): string => (string) $title)
                ->all();

            $repeats = [];

            foreach ($titles as $title) {
                if ($guard->isRepeat($title, $historyTitles)) {
                    $repeats[] = $title;
                }
            }

            $duplicateKeys = $ideas
                ->groupBy('idea_key')
                ->filter(fn ($group): bool => $group->count() > 1)
                ->keys()
                ->all();

            $semanticDuplicates += count($semantic);
            $exactDuplicates += count($exact);
            $historyRepeats += count($repeats);

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'active_titles' => $titles,
                'exact_duplicate_titles' => $exact,
                'semantic_duplicates' => $semantic,
                'repeats_used_dismissed_or_retired' => $repeats,
                'duplicate_idea_keys' => $duplicateKeys,
            ];
        }

        return [
            'summary' => [
                'exact_duplicates' => $exactDuplicates,
                'semantic_duplicates' => $semanticDuplicates,
                'repeats_of_used_dismissed_or_retired' => $historyRepeats,
                'similarity_threshold' => ContentIdeaRepetitionGuard::SIMILARITY_THRESHOLD,
            ],
            'locations' => $locations,
        ];
    }

    /**
     * Rule-based guard against unsupported claims. It is a review aid, not a
     * substitute for human review: a rule only fires when the idea mentions a
     * claim type that the verified context does not support.
     *
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array{summary: array<string, int>, rules: array<int, array<string, string>>, findings: array<int, array<string, mixed>>}
     */
    private function unsupportedFactChecks(array $evaluations): array
    {
        $rules = app(ContentOpportunityGroundingGuard::class)->rules();

        $findings = [];
        $counts = [];

        foreach ($rules as $rule) {
            $counts[$rule['code']] = 0;
        }

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $contextText = $this->contextText($evaluation['context']);

            foreach ($evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $ideaText = $this->ideaText($idea, $rule['fields'] ?? null);

                foreach ($rules as $rule) {
                    if (preg_match($rule['pattern'], $ideaText, $matches) !== 1) {
                        continue;
                    }

                    $supported = $rule['support'] !== [] && $this->contextSupports($contextText, $rule['support']);
                    $counts[$rule['code']]++;

                    $findings[] = [
                        'location_id' => (int) $location->id,
                        'location' => (string) $location->name,
                        'rule' => $rule['code'],
                        'idea' => (string) $idea->title,
                        'matched' => $matches[0],
                        'supported_by_verified_context' => $supported,
                        'verdict' => $supported ? 'supported' : 'unsupported',
                    ];
                }
            }
        }

        $unsupported = array_values(array_filter($findings, fn (array $finding): bool => $finding['verdict'] === 'unsupported'));

        return [
            'summary' => [
                'active_ideas_checked' => array_sum(array_map(fn (array $evaluation): int => $evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES)->count(), $evaluations)),
                'findings' => count($findings),
                'supported_findings' => count($findings) - count($unsupported),
                'unsupported_facts' => count($unsupported),
                'rules_with_findings' => count(array_filter($counts, fn (int $count): bool => $count > 0)),
            ],
            'rules' => array_map(fn (array $rule): array => ['code' => $rule['code'], 'pattern' => $rule['pattern']], $rules),
            'rule_counts' => $counts,
            'findings' => $findings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function browserQaSummary(): array
    {
        $runDir = (string) ($this->option('qa-run-dir') ?? '');
        $screenshots = [];

        if ($runDir === '') {
            $candidates = glob(base_path('.browser-qa/screenshots/content-ideas-*')) ?: [];
            sort($candidates);
            $runDir = (string) (end($candidates) ?: '');
        }

        if ($runDir !== '' && File::isDirectory($runDir)) {
            foreach (File::files($runDir) as $file) {
                $screenshots[] = $file->getFilename();
            }

            sort($screenshots);
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'flow' => 'bin/greplio-browser-qa --flow=content-ideas',
            'run_dir' => $runDir,
            'checks' => (string) ($this->option('qa-checks') ?? ''),
            'screenshots' => $screenshots,
            'notes' => (string) ($this->option('qa-notes') ?? ''),
            'tenant' => '49d2c5a6-157a-406a-a547-84cc376fd2c8',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function architectureAudit(): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'current_surfaces' => [
                ['surface' => 'Content Ideas (What to post next)', 'entry' => 'app/Filament/Dashboard/Pages/ContentIdeas.php', 'role' => 'primary customer workflow, Step 29A'],
                ['surface' => 'Google Posts', 'entry' => 'app/Filament/Dashboard/Resources/GooglePosts/GooglePostResource.php', 'role' => 'draft/review/publish workflow, unchanged'],
                ['surface' => 'Content sources', 'entry' => 'app/Filament/Dashboard/Resources/LocationContentIdeas/LocationContentIdeaResource.php', 'role' => 'secondary, nav-hidden, reached from Google Posts'],
                ['surface' => 'Suggestions (legacy)', 'entry' => 'app/Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php', 'role' => 'rollback only, nav hidden while Content Ideas is enabled'],
                ['surface' => 'Google Content landing (legacy)', 'entry' => 'app/Filament/Dashboard/Pages/GoogleContent.php', 'role' => 'nav-hidden landing, now links to Content Ideas and Content sources'],
                ['surface' => 'Location Growth Plans', 'entry' => 'app/Filament/Dashboard/Resources/LocationGrowthPlans/LocationGrowthPlanResource.php', 'role' => 'customer-confirmed guardrail facts, unchanged'],
                ['surface' => 'Event opportunities / event post ideas (legacy)', 'entry' => 'app/Filament/Dashboard/Resources/LocationSeoEventOpportunities', 'role' => 'local event discovery feeding the context packet'],
            ],
            'current_nav_items' => [
                'Content Ideas (Growth) — visible',
                'Google Posts (Growth) — visible',
                'Content sources — nav hidden (Google Posts action)',
                'Suggestions — nav hidden while Content Ideas is enabled',
                'Google Content — nav hidden',
            ],
            'current_models' => [
                'App\\Models\\ContentIdea (content_ideas)',
                'App\\Models\\LocationContentIdea (location_content_ideas)',
                'App\\Models\\LocationSeoSuggestion (location_seo_suggestions)',
                'App\\Models\\LocationSeoEventOpportunity (location_seo_event_opportunities)',
                'App\\Models\\LocationGrowthPlan (location_growth_plans)',
                'App\\Models\\GooglePost (google_posts)',
            ],
            'current_tables' => [
                'content_ideas',
                'location_content_ideas',
                'location_seo_suggestions',
                'location_seo_event_opportunities',
                'location_growth_plans',
                'google_posts',
            ],
            'current_generators' => [
                'App\\Services\\Greplio\\ContentIdeas\\ContentOpportunityIntelligenceEngine (Step 29A, AI)',
                'App\\Services\\Greplio\\ContentIdeas\\ContentOpportunityMaterializer',
                'App\\Jobs\\Greplio\\AnalyzeContentOpportunitiesJob (content-intelligence queue)',
                'App\\Services\\Greplio\\LocationSeoSuggestionService / LocationSeoSuggestionQueueService (legacy)',
                'App\\Services\\Greplio\\GoogleContentManagerDecisionService (legacy prepared posts)',
            ],
            'current_data_sources' => [
                'verified Google profile snapshot (category, categories, description, services, attributes)',
                'customer-confirmed business facts (LocationGrowthPlan services/products/offers/events/notes)',
                'customer-approved content sources (LocationContentIdea)',
                'brand voice settings',
                'recent published/prepared posts (GooglePost, LocationSeoSuggestion)',
                'recent positive review themes (4-5 star reviews only)',
                'discovered local events (LocationSeoEventOpportunity)',
                'current date and season',
            ],
            'current_duplication' => [
                'Suggestions vs Content Ideas both proposed what to publish',
                'Ideas & Sources vs Content sources naming for the same records',
                'Google Posts sources action vs the Sources resource',
                'prepared recommendations (Content Manager) vs Content Ideas proposals',
            ],
            'reusable' => [
                'GreplioAiRouter + services.greplio.ai_manager task configuration',
                'ContentOpportunityFactsBuilder context packet',
                'ContentIdeaRepetitionGuard semantic comparison',
                'AnalyzeContentOpportunitiesJob queue + fingerprint gate',
                'Google Posts draft workflow as the prepare/review handoff',
                'authenticated review-artifact download pattern',
            ],
            'hidden_from_customers' => [
                'raw prompts, provider/model names, prompt versions',
                'source IDs, embeddings, cluster metadata, scoring internals, AI confidence',
                'SEO metadata and internal issue codes',
                'DataForSEO and other provider/debug wording',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    private function recentTopics(array $context): array
    {
        $facts = (array) ($context['facts']['recent_content_history'] ?? []);
        $topics = [];

        foreach ($facts as $value) {
            if (is_string($value) && trim($value) !== '') {
                $topics[] = $value;

                continue;
            }

            if (! is_array($value)) {
                continue;
            }

            foreach ($value as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $topics[] = $entry;
                } elseif (is_array($entry)) {
                    foreach (['title', 'topic', 'subject'] as $key) {
                        if (isset($entry[$key]) && is_string($entry[$key])) {
                            $topics[] = $entry[$key];
                        }
                    }
                }
            }
        }

        return $topics;
    }

    /**
     * @param  array<int, string>  $topics
     */
    private function nearestTopic(string $title, array $topics): ?string
    {
        $closest = null;
        $best = 0.0;

        foreach ($topics as $topic) {
            if (trim($topic) === '') {
                continue;
            }

            $similarity = $this->similarity($title, $topic);

            if ($similarity > $best) {
                $best = $similarity;
                $closest = $topic;
            }
        }

        return $best >= ContentIdeaRepetitionGuard::SIMILARITY_THRESHOLD ? $closest : null;
    }

    private function similarity(string $left, string $right): float
    {
        $guard = new ContentIdeaRepetitionGuard;
        $leftTokens = $guard->tokens($left);
        $rightTokens = $guard->tokens($right);

        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }

        return count(array_intersect($leftTokens, $rightTokens)) / max(1, min(count($leftTokens), count($rightTokens)));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function contextText(array $context): string
    {
        return mb_strtolower((string) json_encode($context['facts'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param  array<int, string>  $support
     */
    private function contextSupports(string $contextText, array $support): bool
    {
        foreach ($support as $needle) {
            if ($needle !== '' && str_contains($contextText, mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>|null  $fields
     */
    private function ideaText(ContentIdea $idea, ?array $fields = null): string
    {
        $points = is_array($idea->key_points) ? implode(' ', array_map('strval', $idea->key_points)) : '';

        $available = [
            'title' => (string) $idea->title,
            'why_now' => (string) $idea->why_now,
            'content_angle' => (string) $idea->content_angle,
            'key_points' => $points,
            'suggested_visual' => (string) $idea->suggested_visual,
        ];

        if ($fields !== null) {
            $available = array_intersect_key($available, array_flip($fields));
        }

        return trim(implode(' ', array_filter($available, fn (string $value): bool => $value !== '')));
    }

    /**
     * @param  array<int, string>  $paths
     * @return array{passed: bool, matches: array<int, string>}
     */
    private function secretScan(array $paths): array
    {
        $pattern = '/(sk-[a-z0-9]{16,}|api[_-]?key\s*[:=]|authorization:\s*bearer|password\s*[:=])/i';
        $matches = [];

        foreach ($paths as $path) {
            if (! File::exists($path)) {
                continue;
            }

            if (preg_match_all($pattern, (string) File::get($path), $found) > 0) {
                $matches[] = basename($path).': '.implode(', ', array_slice($found[0], 0, 3));
            }
        }

        return ['passed' => $matches === [], 'matches' => $matches];
    }

    /**
     * @return array<int, string>
     */
    private function sourceFiles(): array
    {
        return [
            'app/Models/ContentIdea.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityFactsBuilder.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityGroundingGuard.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityIntelligenceEngine.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityMaterializer.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityResult.php',
            'app/Services/Greplio/ContentIdeas/ContentIdeaRepetitionGuard.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityPoolService.php',
            'app/Services/Greplio/ContentIdeas/ContentOpportunityForensics.php',
            'app/Services/Greplio/ContentIdeas/ContentIdeaVisualGuidance.php',
            'app/Services/Greplio/ContentIdeas/ContentIdeaVisualGuidanceService.php',
            'app/Services/Greplio/GooglePostCopyContextBuilder.php',
            'app/Jobs/Greplio/AnalyzeContentOpportunitiesJob.php',
            'app/Console/Commands/GreplioContentIdeasShadowCommand.php',
            'app/Console/Commands/GreplioContentIdeasArchiveCommand.php',
            'app/Filament/Dashboard/Pages/ContentIdeas.php',
            'tests/Feature/ContentIdeasStep29ATest.php',
            'tests/Feature/ContentIdeasShadowStep29ATest.php',
            'tests/Feature/ContentIdeasStep29BTest.php',
            'tests/Feature/ContentIdeasVisualAssetTruthStep29B1Test.php',
            'tests/browser-qa/content-ideas-audit.mjs',
        ];
    }

    private function pretty(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
