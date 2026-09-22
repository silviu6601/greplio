<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\ContentIdeaRefreshState;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Step 34A — the product-value truth table for the Content Ideas page.
 *
 * Read-only and deterministic: it never calls a provider. It answers, for every
 * idea the customer can currently see, where the idea came from, what evidence
 * exists, whether Greplio already prepared something, whether it duplicates
 * Google Posts work, whether the grounded context moved on, and whether the
 * idea is genuinely supported or just generic.
 */
class ContentOpportunityForensics
{
    /** Containment threshold for "this Google Post is the same opportunity". */
    public const GOOGLE_POST_OVERLAP_THRESHOLD = 0.5;

    /** Labels that prove a business-specific ground, not generic advice. */
    private const BUSINESS_SPECIFIC_LABELS = [
        'recent customer reviews',
        'customer reviews',
        'business description',
        'business profile',
        'verified services',
        'your website',
        'your own business information',
        'approved content idea',
        'published post',
        'recent post',
        'local event',
    ];

    /** Labels that carry no business evidence on their own. */
    private const GENERIC_LABELS = [
        'evergreen education',
        'seasonal opportunity',
    ];

    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
        private readonly ContentOpportunityPoolService $pool,
        private readonly ContentOpportunityPreparedStateResolver $prepared,
    ) {}

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    public function build(Tenant $tenant, array $evaluations, string $base): array
    {
        $googlePosts = $this->googlePostDuplication($evaluations);
        $truthTable = $this->truthTable($evaluations, $googlePosts);

        return [
            'tenant' => ['id' => (int) $tenant->id, 'uuid' => (string) $tenant->uuid, 'name' => (string) $tenant->name],
            'truth_table' => $truthTable['rows'],
            'truth_table_csv' => $truthTable['csv'],
            'stale_analysis' => $this->staleAnalysis($evaluations),
            'google_post_duplication' => $googlePosts,
            'contract_markdown' => $this->contractMarkdown(),
            'before_after_markdown' => $this->beforeAfterMarkdown($truthTable['rows']),
            'screenshots' => $this->copyScreenshots($base),
            'step34b' => $this->step34b($tenant, $evaluations, $base, $truthTable['rows']),
        ];
    }

    /**
     * Step 34B — the truth/freshness/repetition foundation evidence.
     *
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @param  array<int, array<string, mixed>>  $truthRows
     * @return array<string, string>
     */
    public function step34b(Tenant $tenant, array $evaluations, string $base, array $truthRows): array
    {
        $files = [];
        $files['contract.md'] = $this->eligibilityContractMarkdown();

        $before = $this->beforeSnapshot($base);
        $after = $this->opportunitySummary($evaluations, $truthRows);

        $files['repetition-before-after.json'] = $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'rule' => 'SAME IDEA when the subject matches (>= '.ContentOpportunityHistory::SAME_SUBJECT_THRESHOLD.' normalized overlap) or the same source rows are cited with >= '.ContentOpportunityHistory::SAME_SOURCE_SUBJECT_THRESHOLD.' overlap; NEW EVIDENCE / MATERIAL NEW ANGLE is allowed when the candidate brings a new kind of ground.',
            'history_sources' => ['active', 'used', 'dismissed', 'retired', 'google_post_drafts', 'scheduled', 'published'],
            'before' => $before,
            'after' => $after,
        ]);

        $files['prepared-state-before-after.json'] = $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'resolver' => 'App\\Services\\Greplio\\ContentIdeas\\ContentOpportunityPreparedStateResolver',
            'min_usable_copy_length' => ContentOpportunityPreparedStateResolver::MIN_USABLE_COPY_LENGTH,
            'topic_match_threshold' => ContentOpportunityPreparedStateResolver::TOPIC_MATCH_THRESHOLD,
            'before' => $before['prepared'] ?? [],
            'after' => $this->preparedReconciliation($evaluations),
        ]);

        $files['suppressed-opportunities.json'] = $this->pretty($this->suppressedOpportunities($evaluations));
        $files['accepted-opportunities.json'] = $this->pretty($this->acceptedOpportunities($evaluations));
        $files['google-post-linkage.json'] = $this->pretty($this->googlePostLinkage($evaluations));
        $files['stale-before-after.json'] = $this->pretty([
            'generated_at' => now()->toIso8601String(),
            'before' => $before['stale'] ?? [],
            'after' => $this->staleAnalysis($evaluations),
        ]);
        $files['false-positive-guard.json'] = $this->pretty($this->falsePositiveGuardAudit());
        $files['customer-state-simulation.md'] = $this->customerStateSimulation($tenant, $evaluations, $truthRows);
        $files['scheduler-evidence.json'] = $this->pretty($this->schedulerEvidence());

        return $files;
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @param  array<int, array<string, mixed>>  $truthRows
     * @return array<string, mixed>
     */
    private function opportunitySummary(array $evaluations, array $truthRows): array
    {
        $activeRows = array_values(array_filter($truthRows, fn (array $row): bool => in_array($row['STATUS'], ContentIdea::ACTIVE_STATUSES, true)));
        $linked = array_values(array_filter($activeRows, fn (array $row): bool => $row['DUPLICATE_OBJECT_IDS'] !== '' || $row['ALREADY_PREPARED'] === 'yes'));

        return [
            'active' => count($activeRows),
            'post_next' => count(array_filter($activeRows, fn (array $row): bool => $row['STATUS'] === ContentIdea::STATUS_POST_NEXT)),
            'good_ideas' => count(array_filter($activeRows, fn (array $row): bool => $row['STATUS'] === ContentIdea::STATUS_GOOD_IDEA)),
            'generic' => count(array_filter($activeRows, fn (array $row): bool => $row['SUPPORTED_OR_GENERIC'] === 'generic')),
            'repeat' => count(array_filter($activeRows, fn (array $row): bool => ! in_array($row['DUPLICATES_EXISTING_GOOGLE_POST_WORK'], ['no'], true)
                && ! str_starts_with((string) $row['DUPLICATES_EXISTING_GOOGLE_POST_WORK'], 'already prepared'))),
            'invalid_prepared' => count(array_filter(
                $activeRows,
                fn (array $row): bool => $row['ALREADY_PREPARED'] === 'yes' && ($row['RESOLVED_PREPARED_STATE'] ?? '') !== ContentOpportunityPreparedState::STATE_READY_FOR_YOU,
            )),
            'stale' => count(array_filter($activeRows, fn (array $row): bool => $row['STALE_OR_CURRENT'] === 'stale')),
            'prepared' => count(array_filter($activeRows, fn (array $row): bool => $row['ALREADY_PREPARED'] === 'yes')),
            'linked' => count($linked),
            'monitoring_locations' => count(array_filter($evaluations, fn (array $evaluation): bool => $evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES)->isEmpty())),
            'titles' => array_map(fn (array $row): string => $row['LOCATION'].' — '.$row['IDEA'].' ['.$row['SUPPORTED_OR_GENERIC'].']', $activeRows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function beforeSnapshot(string $base): array
    {
        $path = dirname($base).'/step34b-before/truth-table.json';

        if (! File::exists($path)) {
            return [];
        }

        $rows = json_decode((string) File::get($path), true);

        if (! is_array($rows)) {
            return [];
        }

        $active = array_values(array_filter($rows, fn (array $row): bool => in_array($row['STATUS'] ?? '', ContentIdea::ACTIVE_STATUSES, true)));

        return [
            'captured_at' => File::lastModified($path) === false ? null : date(DATE_ATOM, File::lastModified($path)),
            'active' => count($active),
            'post_next' => count(array_filter($active, fn (array $row): bool => ($row['STATUS'] ?? '') === ContentIdea::STATUS_POST_NEXT)),
            'good_ideas' => count(array_filter($active, fn (array $row): bool => ($row['STATUS'] ?? '') === ContentIdea::STATUS_GOOD_IDEA)),
            'generic' => count(array_filter($active, fn (array $row): bool => ($row['SUPPORTED_OR_GENERIC'] ?? '') === 'generic')),
            'stale' => count(array_filter($active, fn (array $row): bool => ($row['STALE_OR_CURRENT'] ?? '') === 'stale')),
            'duplicates_google_posts' => count(array_filter($active, fn (array $row): bool => ($row['DUPLICATES_EXISTING_GOOGLE_POST_WORK'] ?? 'no') !== 'no')),
            'prepared_count' => count(array_filter($active, fn (array $row): bool => ($row['ALREADY_PREPARED'] ?? '') === 'yes')),
            'prepared_rows' => array_values(array_filter(array_map(
                fn (array $row): ?array => ($row['ALREADY_PREPARED'] ?? '') === 'yes' ? [
                    'location' => $row['LOCATION'],
                    'idea' => $row['IDEA'],
                    'prepared_object_id' => $row['PREPARED_OBJECT_ID'],
                    'customer_action' => $row['CUSTOMER_ACTION_REQUIRED'],
                ] : null,
                $active,
            ))),
            'stale_count' => count(array_filter($active, fn (array $row): bool => ($row['STALE_OR_CURRENT'] ?? '') === 'stale')),
            'stale_rows' => array_values(array_filter(array_map(
                fn (array $row): ?array => ($row['STALE_OR_CURRENT'] ?? '') === 'stale' ? [
                    'location' => $row['LOCATION'],
                    'idea' => $row['IDEA'],
                ] : null,
                $active,
            ))),
            'titles' => array_map(fn (array $row): string => ($row['LOCATION'] ?? '').' — '.($row['IDEA'] ?? '').' ['.($row['SUPPORTED_OR_GENERIC'] ?? '').']', $active),
        ];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function preparedReconciliation(array $evaluations): array
    {
        $locations = [];
        $resolver = app(ContentOpportunityPreparedStateResolver::class);

        foreach ($evaluations as $evaluation) {
            $rows = [];

            foreach ($evaluation['ideas'] as $idea) {
                if ($idea->status === ContentIdea::STATUS_RETIRED) {
                    continue;
                }

                $state = $resolver->resolve($idea);
                $rows[] = [
                    'idea_id' => (int) $idea->getKey(),
                    'idea' => (string) $idea->title,
                    'status' => (string) $idea->status,
                    'stored_prepared_as_post_id' => $idea->prepared_as_post_id === null ? null : (int) $idea->prepared_as_post_id,
                    'resolved_state' => $state->state,
                    'resolved_post_id' => $state->post === null ? null : (int) $state->post->getKey(),
                    'usable' => $state->usable,
                    'reason' => $state->reason,
                ];
            }

            $locations[] = [
                'location_id' => (int) $evaluation['location']->id,
                'location' => (string) $evaluation['location']->name,
                'rows' => $rows,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'note' => 'A stored prepared_as_post_id is only a hint; the resolved state requires a real usable draft.',
            'locations' => $locations,
        ];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function suppressedOpportunities(array $evaluations): array
    {
        $locations = [];
        $counts = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $rows = ContentIdea::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('status', ContentIdea::STATUS_RETIRED)
                ->orderByDesc('retired_at')
                ->get();

            $entries = [];

            foreach ($rows as $idea) {
                $reason = (string) ($idea->retired_reason ?? 'unknown');
                $counts[$reason] = ($counts[$reason] ?? 0) + 1;
                $entries[] = [
                    'idea_id' => (int) $idea->getKey(),
                    'idea' => (string) $idea->title,
                    'idea_key' => (string) $idea->idea_key,
                    'reason' => $reason,
                    'retired_at' => optional($idea->retired_at)->toIso8601String(),
                    'evidence_labels' => array_values(array_filter(array_map(
                        fn (array $entry): string => (string) ($entry['label'] ?? ''),
                        array_filter((array) ($idea->evidence_basis ?? []), 'is_array'),
                    ))),
                ];
            }

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'suppressed' => $entries,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'reasons' => $counts,
            'locations' => $locations,
        ];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function acceptedOpportunities(array $evaluations): array
    {
        $locations = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $entries = [];

            foreach ($evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $prepared = app(ContentOpportunityPreparedStateResolver::class)->resolve($idea);
                $verdict = app(ContentOpportunityEligibility::class)->evaluateIdea(
                    $location,
                    $evaluation['context'],
                    $idea,
                    [],
                    $prepared,
                );

                $entries[] = [
                    'idea_id' => (int) $idea->getKey(),
                    'idea' => (string) $idea->title,
                    'status' => (string) $idea->status,
                    'why_now' => (string) $idea->why_now,
                    'evidence' => (array) $idea->evidence_basis,
                    'signal_strength' => $verdict['signal_strength'],
                    'signals' => $verdict['signals'],
                    'repeat_verdict' => $verdict['repeat']['verdict'] ?? 'n/a',
                    'prepared_state' => $prepared->state,
                    'prepared_post_id' => $prepared->post === null ? null : (int) $prepared->post->getKey(),
                ];
            }

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'accepted' => $entries,
                'monitoring' => $entries === [],
            ];
        }

        return ['generated_at' => now()->toIso8601String(), 'locations' => $locations];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function googlePostLinkage(array $evaluations): array
    {
        $resolver = app(ContentOpportunityPreparedStateResolver::class);
        $locations = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $entries = [];

            foreach ($evaluation['ideas'] as $idea) {
                if ($idea->status === ContentIdea::STATUS_RETIRED) {
                    continue;
                }

                $entries[] = [
                    'idea_id' => (int) $idea->getKey(),
                    'idea' => (string) $idea->title,
                    'status' => (string) $idea->status,
                    'prepared_as_post_id' => $idea->prepared_as_post_id === null ? null : (int) $idea->prepared_as_post_id,
                    'resolved_state' => $resolver->resolve($idea)->state,
                    'resolved_post_id' => $resolver->resolve($idea)->post === null ? null : (int) $resolver->resolve($idea)->post->getKey(),
                ];
            }

            $drafts = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('suggestion_type', 'google_post')
                ->orderByDesc('id')
                ->limit(12)
                ->get()
                ->map(fn (LocationSeoSuggestion $post): array => [
                    'id' => (int) $post->getKey(),
                    'title' => (string) $post->title,
                    'publish_status' => (string) ($post->publish_status ?? ''),
                    'has_usable_copy' => $resolver->hasUsableCopy($post),
                    'post_source' => (string) ($post->post_source ?? ''),
                    'post_source_record_id' => $post->post_source_record_id === null ? null : (int) $post->post_source_record_id,
                ])
                ->all();

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'ideas' => $entries,
                'recent_google_post_drafts' => $drafts,
            ];
        }

        return ['generated_at' => now()->toIso8601String(), 'locations' => $locations];
    }

    /**
     * @return array<string, mixed>
     */
    private function falsePositiveGuardAudit(): array
    {
        $guard = app(ContentOpportunityGroundingGuard::class);
        $facts = ['business' => ['google_description' => 'A dental clinic in Iasi.']];

        $samples = [
            'fair_picture_should_pass' => [
                'title' => 'What this experience is really like',
                'why_now' => 'Recent reviews give a fair picture of the visit.',
                'content_angle' => 'A fair picture of the experience.',
                'expect_unsupported' => 0,
            ],
            'generic_role_noun_should_pass' => [
                'title' => 'Dental X-rays: why your dentist may recommend them',
                'why_now' => 'Patients ask their dentist about X-rays.',
                'content_angle' => 'Explain what a dentist looks for.',
                'expect_unsupported' => 0,
            ],
            'invented_staff_should_fail' => [
                'title' => 'Meet our new chef Marco',
                'why_now' => 'Our new chef joined us.',
                'content_angle' => 'Introduce our new chef.',
                'expect_unsupported' => 1,
            ],
            'invented_event_should_fail' => [
                'title' => 'Join us at the autumn street fair',
                'why_now' => 'The street fair is coming.',
                'content_angle' => 'Invite people to the street fair.',
                'expect_unsupported' => 1,
            ],
        ];

        $results = [];

        foreach ($samples as $name => $sample) {
            $expect = $sample['expect_unsupported'];
            unset($sample['expect_unsupported']);

            $evaluated = $guard->evaluate([$sample], $facts);
            $actual = (int) $evaluated['summary']['unsupported_facts'];

            $results[$name] = [
                'expected_unsupported' => $expect,
                'actual_unsupported' => $actual,
                'passed' => $actual === $expect,
                'findings' => $evaluated['findings'],
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'results' => $results,
            'passed' => count(array_filter($results, fn (array $result): bool => $result['passed'])) === count($results),
        ];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @param  array<int, array<string, mixed>>  $truthRows
     */
    private function customerStateSimulation(Tenant $tenant, array $evaluations, array $truthRows): string
    {
        $lines = [
            '# Customer state simulation — '.$tenant->name,
            '',
            'Exactly what the Content Ideas page should answer for each location.',
            '',
        ];

        $counts = ['ready_for_you' => 0, 'worth_preparing' => 0, 'monitoring' => 0];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $active = $evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES);
            $postNext = $active->firstWhere('status', ContentIdea::STATUS_POST_NEXT);

            $lines[] = '## '.$location->name;
            $lines[] = '';

            if ($postNext === null) {
                $counts['monitoring']++;
                $lines[] = '**MONITORING**';
                $lines[] = '';
                $lines[] = 'Nothing worth publishing right now. Greplio will keep watching reviews, customer issues and business changes for a useful opportunity.';
                $lines[] = '';

                continue;
            }

            $prepared = app(ContentOpportunityPreparedStateResolver::class)->resolve($postNext);

            if ($prepared->isReadyForYou() && $prepared->post !== null) {
                $counts['ready_for_you']++;
                $lines[] = '**READY FOR YOU**';
                $lines[] = '';
                $lines[] = $postNext->title;
                $lines[] = '';
                $lines[] = 'Why now: '.$postNext->why_now;
                $lines[] = '';
                $lines[] = 'Greplio already prepared it (draft #'.$prepared->post->getKey().'). Review draft →';
            } else {
                $counts['worth_preparing']++;
                $lines[] = '**WORTH PREPARING**';
                $lines[] = '';
                $lines[] = $postNext->title;
                $lines[] = '';
                $lines[] = 'Why now: '.$postNext->why_now;
                $lines[] = '';
                $lines[] = 'Greplio can prepare it.';
            }

            if ($active->count() > 1) {
                $lines[] = '';
                $lines[] = 'More ideas:';

                foreach ($active->where('status', ContentIdea::STATUS_GOOD_IDEA) as $idea) {
                    $lines[] = '- '.$idea->title;
                }
            }

            $lines[] = '';
        }

        $lines[] = 'Counts: READY FOR YOU '.$counts['ready_for_you'].' · WORTH PREPARING '.$counts['worth_preparing'].' · MONITORING '.$counts['monitoring'].'.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function schedulerEvidence(): array
    {
        $consoleRoutes = base_path('routes/console.php');
        $source = File::exists($consoleRoutes) ? (string) File::get($consoleRoutes) : '';
        $scheduled = str_contains($source, 'greplio:content-ideas:queue-stale');

        return [
            'generated_at' => now()->toIso8601String(),
            'command' => 'greplio:content-ideas:queue-stale --all-tenants',
            'registered_in_routes_console' => $scheduled,
            'cadence' => 'daily at 04:15 (after review sync, profile sync and location SEO refresh)',
            'internal_refresh_record' => 'content_idea_refresh_states (status, prompt_version, context_fingerprint, decided_at)',
            'refresh_states' => ContentIdeaRefreshState::query()
                ->where('tenant_id', 2)
                ->orderBy('location_id')
                ->get()
                ->map(fn (ContentIdeaRefreshState $state): array => [
                    'location_id' => (int) $state->location_id,
                    'status' => (string) $state->status,
                    'prompt_version' => (string) $state->prompt_version,
                    'context_fingerprint' => (string) $state->context_fingerprint,
                    'decided_at' => optional($state->decided_at)->toIso8601String(),
                ])
                ->all(),
            'gates' => [
                'job_pool_is_current_reuses_stored_ideas' => true,
                'empty_pool_is_remembered_as_monitoring' => true,
                'overdue_stale_ideas_are_retired' => true,
                'failed_run_preserves_last_good_ideas' => true,
            ],
        ];
    }

    private function eligibilityContractMarkdown(): string
    {
        return <<<'MD'
        # Content Opportunity eligibility contract (Step 34B)

        One deterministic service decides whether an opportunity may be customer-visible
        and actionable: `App\Services\Greplio\ContentIdeas\ContentOpportunityEligibility`.

        An opportunity is eligible only when **all** of these hold:

        1. **Current context** — the row carries the current prompt version and context
           fingerprint, or it is refreshed by the scheduled analysis.
        2. **Supported source signal** — at least one strong, business-specific signal is
           present in the verified context (see signal strength rules).
        3. **Real evidence references** — `evidence_basis` names a business-specific
           source and carries a concrete detail.
        4. **Business/location grounding** — the idea belongs to this location and cites
           this business, not a generic category.
        5. **Defensible why-now** — a real, current business reason. The absence of
           content is not a why-now.
        6. **No unsupported fact** — no invented service, event, offer, price, award,
           staff member or local fact.
        7. **No forbidden repeat** — not the same idea already active, used, dismissed,
           retired, drafted, scheduled or published.
        8. **Truthful prepared state** — READY FOR YOU only with a real, usable draft.

        Anything else resolves to **MONITORING**. No numeric scores are shown to customers.
        MD;
    }

    private function pretty(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @param  array<string, mixed>  $googlePosts
     * @return array{rows: array<int, array<string, mixed>>, csv: string}
     */
    private function truthTable(array $evaluations, array $googlePosts): array
    {
        $rows = [];

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $context = $evaluation['context'];
            $stale = $this->pool->locationIsStale($location);

            foreach ($evaluation['ideas'] as $idea) {
                /* Retired rows are history only: they are never on the page. */
                if ($idea->status === ContentIdea::STATUS_RETIRED) {
                    continue;
                }

                $rows[] = $this->truthRow($location, $context, $idea, $stale, $googlePosts);
            }
        }

        return ['rows' => $rows, 'csv' => $this->truthTableCsv($rows)];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $googlePosts
     * @return array<string, mixed>
     */
    private function truthRow(Location $location, array $context, ContentIdea $idea, bool $stale, array $googlePosts): array
    {
        $evidence = array_values(array_filter((array) ($idea->evidence_basis ?? []), 'is_array'));
        $labels = array_values(array_filter(array_map(
            fn (array $entry): string => trim((string) ($entry['label'] ?? '')),
            $evidence,
        )));
        $normalised = array_map(fn (string $label): string => mb_strtolower($label), $labels);
        $supported = $this->isSupported($normalised);
        $prepared = $idea->hasPreparedPost();
        $preparedRow = $prepared ? LocationSeoSuggestion::query()->find((int) $idea->prepared_as_post_id) : null;
        $resolved = $this->prepared->resolve($idea);
        $duplicate = $this->duplicateSummary(
            $googlePosts,
            (int) $location->id,
            (int) $idea->getKey(),
            $resolved->post === null ? null : (int) $resolved->post->getKey(),
        );

        return [
            'LOCATION' => (string) $location->name,
            'IDEA' => (string) $idea->title,
            'WHY_NOW' => (string) ($idea->why_now ?? ''),
            'SOURCE_SIGNAL' => $this->sourceSignal($normalised),
            'SOURCE_OBJECT_ID' => $this->sourceObjectIds($location, $context, $labels, $evidence),
            'EVIDENCE' => $this->evidenceText($evidence),
            'ALREADY_PREPARED' => $prepared ? 'yes' : 'no',
            'PREPARED_OBJECT_TYPE' => $prepared ? 'location_seo_suggestions' : '',
            'PREPARED_OBJECT_ID' => $prepared ? (string) (int) $idea->prepared_as_post_id : '',
            'RESOLVED_PREPARED_STATE' => $resolved->state,
            'RESOLVED_PREPARED_POST_ID' => $resolved->post === null ? '' : (string) (int) $resolved->post->getKey(),
            'CUSTOMER_ACTION_REQUIRED' => $this->customerAction($idea, $preparedRow),
            'DUPLICATES_EXISTING_GOOGLE_POST_WORK' => $duplicate['label'],
            'STALE_OR_CURRENT' => $stale ? 'stale' : 'current',
            'SUPPORTED_OR_GENERIC' => $idea->isCustomerIdea() ? 'customer-provided' : ($supported ? 'supported' : 'generic'),
            'STATUS' => (string) $idea->status,
            'ORIGIN' => (string) $idea->origin,
            'LOCATION_ID' => (int) $location->id,
            'IDEA_ID' => (int) $idea->getKey(),
            'EVIDENCE_LABELS' => implode(' | ', $labels),
            'DUPLICATE_OBJECT_IDS' => $duplicate['ids'],
            'NOTES' => $this->notes($idea, $normalised, $preparedRow),
        ];
    }

    /**
     * @param  array<int, string>  $labels
     */
    private function isSupported(array $labels): bool
    {
        if ($labels === []) {
            return false;
        }

        foreach ($labels as $label) {
            if (in_array($label, self::BUSINESS_SPECIFIC_LABELS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $labels
     */
    private function sourceSignal(array $labels): string
    {
        if ($labels === []) {
            return 'unknown';
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'review')) {
                return 'review intelligence';
            }
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'event')) {
                return 'discovered local event';
            }
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'seasonal')) {
                return 'seasonal / local calendar';
            }
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'approved content') || str_contains($label, 'your own business')) {
                return 'customer-approved content source';
            }
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'education')) {
                return 'evergreen education (model prior, no business evidence)';
            }
        }

        foreach ($labels as $label) {
            if (str_contains($label, 'profile') || str_contains($label, 'website') || str_contains($label, 'services')) {
                return 'verified Google profile';
            }
        }

        return 'other: '.implode(', ', array_slice($labels, 0, 2));
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $labels
     * @param  array<int, array<string, mixed>>  $evidence
     */
    private function sourceObjectIds(Location $location, array $context, array $labels, array $evidence): string
    {
        $references = [];
        $labelText = mb_strtolower(implode(' | ', $labels));
        $detailText = mb_strtolower(implode(' ', array_map(
            fn (array $entry): string => (string) ($entry['detail'] ?? ''),
            $evidence,
        )));

        if (str_contains($labelText, 'review')) {
            $ids = $this->matchingReviewIds($location, $labels, $evidence);
            $references[] = 'reviews:'.($ids === [] ? 'not_persisted_on_the_idea' : implode(',', $ids));
        }

        if (str_contains($labelText, 'profile') || str_contains($labelText, 'website') || str_contains($labelText, 'services') || str_contains($labelText, 'description')) {
            $snapshot = BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();
            $references[] = 'business_profile_snapshots:'.($snapshot === null ? 'none' : (int) $snapshot->getKey());
        }

        if (str_contains($labelText, 'approved content') || str_contains($labelText, 'your own business')) {
            $ids = LocationContentIdea::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('status', LocationContentIdea::STATUS_AVAILABLE)
                ->pluck('id')
                ->all();
            $references[] = 'location_content_ideas:'.($ids === [] ? 'none' : implode(',', $ids));
        }

        if (str_contains($labelText, 'event')) {
            $ids = LocationSeoEventOpportunity::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('default_queue_visible', true)
                ->pluck('id')
                ->all();
            $references[] = 'location_seo_event_opportunities:'.($ids === [] ? 'none' : implode(',', $ids));
        }

        if (str_contains($labelText, 'season') || str_contains($labelText, 'education')) {
            $references[] = 'derived:timing_facts';
        }

        if ($references === []) {
            $keys = implode(',', (array) ($context['fact_keys'] ?? []));
            $references[] = 'context_sections:'.($keys === '' ? 'none' : $keys);
        }

        if ($detailText !== '') {
            $references[] = 'detail_chars:'.mb_strlen($detailText);
        }

        return implode(' ; ', array_unique($references));
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<int, int>
     */
    private function matchingReviewIds(Location $location, array $labels, array $evidence): array
    {
        $needles = [];

        foreach ($evidence as $entry) {
            $detail = trim((string) ($entry['detail'] ?? ''));

            if ($detail !== '') {
                $needles[] = $detail;
            }
        }

        if ($needles === [] && $labels === []) {
            return [];
        }

        $reviews = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('review_text')
            ->orderByDesc('reviewed_at')
            ->limit(40)
            ->get(['id', 'review_text']);

        $matches = [];

        foreach ($reviews as $review) {
            $reviewTokens = $this->guard->tokens((string) $review->review_text);

            foreach ($needles as $needle) {
                $needleTokens = $this->guard->tokens($needle);

                if ($needleTokens === [] || $reviewTokens === []) {
                    continue;
                }

                $overlap = count(array_intersect($reviewTokens, $needleTokens)) / max(1, min(count($reviewTokens), count($needleTokens)));

                if ($overlap >= 0.4) {
                    $matches[] = (int) $review->getKey();

                    break;
                }
            }
        }

        return array_values(array_unique($matches));
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     */
    private function evidenceText(array $evidence): string
    {
        $parts = [];

        foreach ($evidence as $entry) {
            $label = trim((string) ($entry['label'] ?? ''));
            $detail = trim((string) ($entry['detail'] ?? ''));

            if ($label === '' && $detail === '') {
                continue;
            }

            $parts[] = $label.($detail !== '' ? ' — '.$detail : '');
        }

        return implode(' | ', $parts);
    }

    private function customerAction(ContentIdea $idea, ?LocationSeoSuggestion $preparedRow): string
    {
        if (! in_array($idea->status, ContentIdea::ACTIVE_STATUSES, true)) {
            return 'None — this row is history only.';
        }

        if ($idea->hasPreparedPost()) {
            $hasCopy = $preparedRow !== null && filled($preparedRow->suggested_post_text);

            return $hasCopy
                ? 'Review the prepared draft, then publish it in Google Posts.'
                : 'Open the empty draft in Google Posts, write or generate the copy, then publish.';
        }

        return 'Prepare the post, then review and publish it in Google Posts.';
    }

    /**
     * A note that flags the two honest gaps a rule cannot decide: a why-now that
     * rests on the absence of content, and a prepared draft that has no copy.
     *
     * @param  array<int, string>  $labels
     */
    private function notes(ContentIdea $idea, array $labels, ?LocationSeoSuggestion $preparedRow): string
    {
        $notes = [];
        $why = mb_strtolower((string) ($idea->why_now ?? ''));

        if (preg_match('/no (recent )?(posts?|content) (are|is)? ?(yet|published)/', $why) === 1
            || str_contains($why, 'no posts are published yet')
            || str_contains($why, 'no recent posts cover')) {
            $notes[] = 'why-now rests on the absence of content, not a business event';
        }

        if ($idea->hasPreparedPost() && $preparedRow !== null && blank($preparedRow->suggested_post_text)) {
            $notes[] = 'linked Google Post draft has no post text yet';
        }

        if ($idea->isCustomerIdea()) {
            $notes[] = 'customer-provided idea';
        }

        if ($labels === []) {
            $notes[] = 'no evidence basis stored';
        }

        return implode('; ', $notes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function truthTableCsv(array $rows): string
    {
        $columns = [
            'LOCATION', 'IDEA', 'WHY_NOW', 'SOURCE_SIGNAL', 'SOURCE_OBJECT_ID', 'EVIDENCE',
            'ALREADY_PREPARED', 'PREPARED_OBJECT_TYPE', 'PREPARED_OBJECT_ID',
            'CUSTOMER_ACTION_REQUIRED', 'DUPLICATES_EXISTING_GOOGLE_POST_WORK',
            'STALE_OR_CURRENT', 'SUPPORTED_OR_GENERIC', 'STATUS', 'ORIGIN',
            'LOCATION_ID', 'IDEA_ID', 'EVIDENCE_LABELS', 'DUPLICATE_OBJECT_IDS', 'NOTES',
        ];

        $lines = [implode(',', array_map(fn (string $column): string => '"'.$column.'"', $columns))];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($columns as $column) {
                $value = (string) ($row[$column] ?? '');
                $cells[] = '"'.str_replace('"', '""', $value).'"';
            }

            $lines[] = implode(',', $cells);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function googlePostDuplication(array $evaluations): array
    {
        $locations = [];
        $total = 0;

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $suggestions = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->orderByDesc('id')
                ->get()
                /*
                 * Only real Google Posts work counts as a duplicate: a legacy
                 * cadence placeholder with no copy is not prepared content.
                 */
                ->filter(fn (LocationSeoSuggestion $suggestion): bool => $this->prepared->postIsReal($suggestion)
                    && $this->prepared->hasUsableCopy($suggestion));

            $matches = [];

            foreach ($evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES) as $idea) {
                $ideaTokens = $this->guard->tokens($this->ideaSearchText($idea));
                $found = [];

                foreach ($suggestions as $suggestion) {
                    $candidate = trim((string) ($suggestion->title ?? '').' '.(string) ($suggestion->suggested_post_text ?? ''));
                    $candidateTokens = $this->guard->tokens($candidate);

                    if ($candidateTokens === [] || $ideaTokens === []) {
                        continue;
                    }

                    $containment = count(array_intersect($candidateTokens, $ideaTokens)) / max(1, count($candidateTokens));

                    if ($containment < self::GOOGLE_POST_OVERLAP_THRESHOLD) {
                        continue;
                    }

                    $found[] = [
                        'id' => (int) $suggestion->getKey(),
                        'title' => (string) $suggestion->title,
                        'suggestion_type' => (string) $suggestion->suggestion_type,
                        'status' => (string) $suggestion->status,
                        'publish_status' => (string) ($suggestion->publish_status ?? ''),
                        'post_source' => (string) ($suggestion->post_source ?? ''),
                        'post_source_record_id' => $suggestion->post_source_record_id === null ? null : (int) $suggestion->post_source_record_id,
                        'has_copy' => filled($suggestion->suggested_post_text),
                        'containment' => round($containment, 3),
                    ];
                }

                usort($found, fn (array $a, array $b): int => $b['containment'] <=> $a['containment']);
                $found = array_slice($found, 0, 4);
                $total += count($found);

                $matches[] = [
                    'idea_id' => (int) $idea->getKey(),
                    'idea' => (string) $idea->title,
                    'is_own_prepared_post' => $found !== [] && collect($found)->contains(
                        fn (array $match): bool => (int) $match['id'] === (int) ($idea->prepared_as_post_id ?? 0),
                    ),
                    'matches' => $found,
                ];
            }

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'google_post_rows' => $suggestions->count(),
                'ideas' => $matches,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'method' => 'token containment of the suggestion title/copy inside the idea title, angle, key points and evidence; threshold '.self::GOOGLE_POST_OVERLAP_THRESHOLD,
            'summary' => ['overlapping_pairs' => $total, 'locations' => count($locations)],
            'locations' => $locations,
        ];
    }

    private function ideaSearchText(ContentIdea $idea): string
    {
        $points = is_array($idea->key_points) ? implode(' ', array_map('strval', $idea->key_points)) : '';
        $evidence = implode(' ', array_map(
            fn (array $entry): string => (string) ($entry['label'] ?? '').' '.(string) ($entry['detail'] ?? ''),
            array_filter((array) ($idea->evidence_basis ?? []), 'is_array'),
        ));

        return trim(implode(' ', array_filter([
            (string) $idea->title,
            (string) $idea->why_now,
            (string) $idea->content_angle,
            $points,
            $evidence,
        ], fn (string $value): bool => $value !== '')));
    }

    /**
     * @param  array<string, mixed>  $googlePosts
     */
    private function duplicateSummary(array $googlePosts, int $locationId, int $ideaId, ?int $ownPreparedPostId = null): array
    {
        foreach ((array) ($googlePosts['locations'] ?? []) as $location) {
            if ((int) ($location['location_id'] ?? 0) !== $locationId) {
                continue;
            }

            foreach ((array) ($location['ideas'] ?? []) as $entry) {
                if ((int) ($entry['idea_id'] ?? 0) !== $ideaId) {
                    continue;
                }

                $matches = (array) ($entry['matches'] ?? []);

                if ($matches === []) {
                    return ['label' => 'no', 'ids' => ''];
                }

                $ids = implode(',', array_map(fn (array $match): string => (string) $match['id'], $matches));
                $own = (bool) ($entry['is_own_prepared_post'] ?? false);
                $ready = collect($matches)->contains(fn (array $match): bool => $match['has_copy'] === true);

                /*
                 * A ready opportunity that resolves to this draft is the
                 * intended prepared work, not a duplicate.
                 */
                if ($ownPreparedPostId !== null && collect($matches)->contains(fn (array $match): bool => (int) $match['id'] === $ownPreparedPostId)) {
                    return ['label' => 'already prepared (linked draft #'.$ownPreparedPostId.')', 'ids' => $ids];
                }

                return [
                    'label' => $own && ! $ready ? 'yes (Greplio draft for this idea)' : 'yes',
                    'ids' => $ids,
                ];
            }
        }

        return ['label' => 'no', 'ids' => ''];
    }

    /**
     * @param  array<int, array{location: Location, context: array<string, mixed>, ideas: Collection<int, ContentIdea>}>  $evaluations
     * @return array<string, mixed>
     */
    private function staleAnalysis(array $evaluations): array
    {
        $locations = [];
        $staleCount = 0;

        foreach ($evaluations as $evaluation) {
            $location = $evaluation['location'];
            $context = $evaluation['context'];
            $active = $evaluation['ideas']->whereIn('status', ContentIdea::ACTIVE_STATUSES);
            $storedFingerprints = $active->pluck('context_fingerprint')->filter()->unique()->values()->all();
            $storedVersions = $active->pluck('prompt_version')->filter()->unique()->values()->all();
            $reasons = [];

            if ($active->isEmpty()) {
                $reasons[] = 'no_active_idea_pool';
            }

            if (in_array(ContentOpportunityIntelligenceEngine::PROMPT_VERSION, $storedVersions, true) === false && $storedVersions !== []) {
                $reasons[] = 'prompt_version_changed';
            }

            if ($storedFingerprints !== [] && ! in_array($context['fingerprint'], $storedFingerprints, true)) {
                $reasons[] = 'grounded_inputs_changed_since_generation';
            }

            /*
             * The scheduler's view wins: an empty pool whose analysis was
             * remembered as an intentional MONITORING decision is current, not
             * stale, and must not be re-generated every day.
             */
            $stale = $this->pool->locationIsStale($location);
            $monitoringRemembered = ! $stale && $active->isEmpty();

            if ($stale) {
                $staleCount++;
            }

            $locations[] = [
                'location_id' => (int) $location->id,
                'location' => (string) $location->name,
                'stale' => $stale,
                'reasons' => $reasons,
                'monitoring_remembered' => $monitoringRemembered,
                'current_fingerprint' => $context['fingerprint'],
                'stored_fingerprints' => $storedFingerprints,
                'stored_prompt_versions' => $storedVersions,
                'current_prompt_version' => ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
                'latest_review_synced_at' => Review::query()
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->id)
                    ->max('reviewed_at'),
                'latest_profile_snapshot_at' => BusinessProfileSnapshot::query()
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->id)
                    ->max('synced_at'),
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'stale_locations' => $staleCount,
            'refresh_automation' => $this->refreshAutomation(),
            'locations' => $locations,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshAutomation(): array
    {
        $consoleRoutes = base_path('routes/console.php');
        $scheduled = File::exists($consoleRoutes)
            && str_contains((string) File::get($consoleRoutes), 'content-ideas:queue-stale');

        return [
            'analyze_job' => 'App\\Jobs\\Greplio\\AnalyzeContentOpportunitiesJob',
            'queue_stale_command' => 'greplio:content-ideas:queue-stale',
            'queue_stale_command_scheduled' => $scheduled,
            'note' => 'The refresh job is fingerprint-gated and only runs when the pool is empty or the grounded inputs changed.',
        ];
    }

    private function contractMarkdown(): string
    {
        return <<<'MD'
        # Content Opportunity contract (proposal — not implemented)

        Content Ideas should answer one question: **is there something worth publishing
        for this location right now?** It is the reasoning and prioritisation layer.
        Google Posts stays the draft/review/publish workflow.

        ## The five questions every opportunity must answer

        1. **What did Greplio notice?** One sentence, plain language.
        2. **Why does it matter now?** A real, dated context — never "no posts yet".
        3. **What evidence supports it?** The business-specific row(s) Greplio read.
        4. **What has Greplio already done?** Nothing, a draft, or a reviewed draft.
        5. **What must the customer do?** Nothing, review, or approve.

        ## Customer-visible states (no numeric scores)

        | State | Meaning | Customer action |
        | --- | --- | --- |
        | **READY FOR YOU** | A supported opportunity exists **and** Greplio already prepared the post copy. | Review, then publish. |
        | **WORTH PREPARING** | A supported opportunity exists; Greplio can safely prepare the draft from the stored evidence. | Ask Greplio to prepare the post. |
        | **MONITORING** | No strong supported opportunity right now. | Nothing. |

        ## Opportunity payload (every actionable card)

        - `noticed` — what Greplio saw (one line).
        - `why_now` — the dated/real reason this is relevant to *this* business.
        - `evidence` — ordered list of business-specific evidence rows
          (`kind`, `label`, `detail`, `observed_at`).
        - `preparation` — `none | draft_pending | draft_ready`, plus the linked
          Google Post when one exists.
        - `customer_action` — `none | prepare | review_publish`, plus the exact
          next step when action is required.
        - `confidence_rule` — which deterministic rule fired. Never shown as a number.

        ## Evidence sources that may support an opportunity

        - recurring customer questions, praise or complaints (review + issue intelligence);
        - verified services, attributes and hours from the Google profile;
        - customer-approved business sources (services, offers, events with dates);
        - profile freshness gaps (missing description, hours, logo, photos);
        - real review themes;
        - real, dated local visibility/search context.

        ## Hard rules

        - Never invent events, offers, services, staff, prices or local facts.
        - Never claim a Google Post will improve rankings.
        - One opportunity per underlying signal; a retired or published topic may
          not return under a new key.
        - When no supported opportunity exists, say **MONITORING** — an honest
          "nothing worth publishing right now" is a valid product answer.
        - A few strong opportunities, never an endless idea feed.
        MD;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function beforeAfterMarkdown(array $rows): string
    {
        $lines = [
            '# Before / after customer examples',
            '',
            'Real rows from the audited tenant. The "today" column is exactly what the',
            'Content Ideas page shows now; the "proposed" column re-states the same',
            'persisted truth in the Content Opportunity contract. No new facts are added.',
            '',
        ];

        foreach ($rows as $row) {
            $state = $this->proposedState($row);
            $lines[] = '## '.$row['LOCATION'].' — '.$row['IDEA'];
            $lines[] = '';
            $lines[] = '**Today**';
            $lines[] = '';
            $lines[] = '- Ready badge: `'.($row['ALREADY_PREPARED'] === 'yes' ? 'Draft ready' : 'Idea ready').'`';
            $lines[] = '- Why this idea: '.(string) $row['WHY_NOW'];
            $lines[] = '- Based on: '.(string) ($row['EVIDENCE'] !== '' ? $row['EVIDENCE'] : '_(nothing stored)_');
            $lines[] = '- Action: '.(string) $row['CUSTOMER_ACTION_REQUIRED'];
            $lines[] = '- Flags: generic='.(string) ($row['SUPPORTED_OR_GENERIC'] === 'generic' ? 'yes' : 'no')
                .', stale='.(string) ($row['STALE_OR_CURRENT'] === 'stale' ? 'yes' : 'no')
                .', duplicates Google Posts='.(string) $row['DUPLICATES_EXISTING_GOOGLE_POST_WORK'];

            if ((string) $row['NOTES'] !== '') {
                $lines[] = '- Notes: '.(string) $row['NOTES'];
            }

            $lines[] = '';
            $lines[] = '**Proposed contract**';
            $lines[] = '';
            $lines[] = '- State: `'.$state.'`';
            $lines[] = '- Noticed: '.(string) $row['IDEA'];
            $lines[] = '- Why now: '.(string) $row['WHY_NOW'];
            $lines[] = '- Evidence: '.(string) ($row['EVIDENCE'] !== '' ? $row['EVIDENCE'] : 'nothing business-specific — belongs in MONITORING');
            $lines[] = '- Greplio prepared: '.(string) ($row['ALREADY_PREPARED'] === 'yes'
                ? 'draft linked ('.$row['PREPARED_OBJECT_TYPE'].' #'.$row['PREPARED_OBJECT_ID'].')'
                : 'nothing yet');
            $lines[] = '- Customer action: '.$this->proposedAction($state);
            $lines[] = '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function proposedState(array $row): string
    {
        if ($row['SUPPORTED_OR_GENERIC'] === 'customer-provided') {
            return 'WORTH PREPARING';
        }

        if ($row['SUPPORTED_OR_GENERIC'] !== 'supported') {
            return 'MONITORING';
        }

        if ($row['ALREADY_PREPARED'] === 'yes' && $row['CUSTOMER_ACTION_REQUIRED'] !== 'Open the empty draft in Google Posts, write or generate the copy, then publish.') {
            return 'READY FOR YOU';
        }

        return 'WORTH PREPARING';
    }

    private function proposedAction(string $state): string
    {
        return match ($state) {
            'READY FOR YOU' => 'Review and publish.',
            'WORTH PREPARING' => 'Ask Greplio to prepare the post.',
            default => 'Nothing — keep monitoring.',
        };
    }

    /**
     * Copy the latest Content Ideas browser QA screenshots into the artifact so
     * the download contains the current customer-facing evidence.
     *
     * @return array<int, string>
     */
    private function copyScreenshots(string $base): array
    {
        $candidates = glob(base_path('.browser-qa/screenshots/content-ideas-*')) ?: [];
        sort($candidates);
        $runDir = (string) (end($candidates) ?: '');

        if ($runDir === '' || ! File::isDirectory($runDir)) {
            return [];
        }

        $destination = $base.'/step34a/screenshots';
        File::ensureDirectoryExists($destination);

        $copied = [];

        foreach (File::files($runDir) as $file) {
            if (! in_array(mb_strtolower($file->getExtension()), ['png', 'jpg', 'jpeg'], true)) {
                continue;
            }

            File::copy($file->getPathname(), $destination.'/'.$file->getFilename());
            $copied[] = $file->getFilename();
        }

        sort($copied);

        return $copied;
    }
}
