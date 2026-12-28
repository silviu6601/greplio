<?php

namespace App\Services\Prospects;

use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\ProspectReport;
use App\Services\BusinessManager\ServiceIdentity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deterministic Growth Opportunity Engine.
 *
 * Combines business knowledge, keyword demand, service mapping, ranking and
 * competitor evidence into prioritized, evidence-backed opportunities. AI is
 * deliberately not used for measurements, counts, comparisons or scores; the
 * scoring model is transparent, testable and configurable.
 */
class GrowthOpportunityEngine
{
    public const RULES_VERSION = 2;

    public const TYPE_WEAK_VISIBILITY = 'weak_visibility';

    public const TYPE_COMPETITOR_GAP = 'competitor_gap';

    public const TYPE_UNMEASURED_OFFERING = 'measurement_needed';

    public const TYPE_UNCONFIRMED_SERVICE = 'unconfirmed_service';

    public const TYPE_PROFILE_IMPROVEMENT = 'profile_improvement';

    public const TYPE_WEBSITE_GAP = 'website_gap';

    public const TYPE_STRONG_PERFORMER = 'monitor_strength';

    public const TYPE_CATEGORY = 'category_opportunity';

    public const TYPE_ATTRIBUTE = 'attribute_gap';

    public const TYPE_INCONSISTENCY = 'information_inconsistency';

    public const TYPE_SEASONAL = 'seasonal_demand';

    public const TYPE_CONTENT = 'content_opportunity';

    /**
     * Initial, configurable scoring hypothesis. All factors are normalized to
     * 0-100; these are internal prioritization weights, not ranking factors.
     *
     * @var array<string, float>
     */
    private const WEIGHTS = [
        'business_relevance' => 0.25,
        'local_demand' => 0.20,
        'commercial_intent' => 0.20,
        'job_value' => 0.15,
        'visibility_gap' => 0.10,
        'feasibility' => 0.10,
    ];

    private const CATEGORY_ORDER = [
        'market' => 0,
        'confirmation' => 1,
        'measurement' => 2,
        'profile_completeness' => 3,
        'monitoring' => 4,
        'integrity' => 5,
    ];

    public function __construct(
        private readonly QueryTaxonomy $taxonomy,
    ) {}

    /**
     * Generate, persist and present opportunities for one report.
     *
     * @return array<string, mixed>
     */
    public function generate(
        ProspectReport $report,
        ?int $tenantId = null,
        ?int $locationId = null,
        ?string $teamId = null,
        bool $persist = true,
    ): array {
        $businessKey = $this->businessKey($report);
        $decisions = $this->decisionState($report, $teamId, $tenantId, $locationId);
        $opportunities = $this->compose($report, $businessKey, $decisions, $tenantId, $locationId, $teamId, $persist);
        $presentation = $this->present($opportunities, $decisions, $report);

        return [
            'rules_version' => self::RULES_VERSION,
            'business_key' => $businessKey,
            'opportunities' => $opportunities,
            'snapshot' => [
                'id' => $this->snapshotId($report, $opportunities),
                'report_id' => $report->getKey(),
                'report_uuid' => (string) $report->uuid,
                'rules_version' => self::RULES_VERSION,
                'generated_at' => now()->toIso8601String(),
                'evidence_fingerprint' => $this->evidenceFingerprint($report),
                'opportunity_count' => count($opportunities),
            ],
            ...$presentation,
        ];
    }

    /**
     * Recurring monitoring for a managed location. Candidates state what the latest observation
     * shows; this engine still owns eligibility, scoring, owner decisions and persistence.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>> highest score first
     */
    public function monitor(ProspectReport $report, array $candidates, int $tenantId, int $locationId, string $rules, string $observedAt): array
    {
        $decisions = $this->decisionState($report, null, $tenantId, $locationId);
        $opportunities = [];

        foreach ($this->dedupeCandidates($candidates) as $candidate) {
            $candidate['evidence']['monitor'] = $rules;

            if ($candidate['type'] === self::TYPE_UNCONFIRMED_SERVICE) {
                $decision = $this->decisionFor($decisions, 'service', (string) $candidate['offering']);
                $candidate['evidence']['decision'] = $decision?->decision;

                if ($decision?->declinesService() === true) {
                    continue;
                }
                if ($decision?->confirmsService() === true) {
                    $candidate['title'] = 'Add '.$candidate['offering'].' to your profile';
                    $candidate['summary'] = 'You confirmed this service. It is not yet on the Google profile.';
                    $candidate['recommended_improvement'] = 'Approve the description below, then add the service to your profile.';
                    $candidate['owner_involvement'] = 'approval';
                    $candidate['factors']['business_relevance'] = 100;
                    $candidate['factors']['feasibility'] = 85;
                    if (($candidate['evidence']['source'] ?? null) === 'category') {
                        $candidate['title'] = 'Set the category '.$candidate['offering'];
                        $candidate['summary'] = 'You told me this category describes your business. It is not on the profile evidence.';
                        $candidate['recommended_improvement'] = 'Add it under categories in your Google Business Profile.';
                    }
                }
            }

            $lifecycle = $this->lifecycleState($candidate, $decisions);
            if ($candidate['type'] === self::TYPE_INCONSISTENCY) {
                $answer = $this->decisionFor($decisions, 'operating', 'status');
                $lifecycle = match (true) {
                    $answer?->declinesService() === true => 'declined',
                    $answer?->isDeferred() === true => 'deferred',
                    default => $lifecycle,
                };
            }

            // Demand alone never qualifies a question the owner has not been asked about.
            if (($candidate['factors']['business_relevance'] ?? null) === 0) {
                continue;
            }

            $candidate['opportunity_category'] = $this->opportunityCategory($candidate['type']);
            $candidate['opportunity_key'] = $this->opportunityKey($candidate);
            [$candidate['score'], $candidate['score_breakdown'], $candidate['missing_factors']] = $this->score($candidate);
            $candidate['priority'] = $this->priority($candidate['score']);
            $candidate['confidence'] = $this->confidence($candidate);
            $candidate['lifecycle_state'] = $lifecycle;
            $candidate['evidence_coverage'] = round((float) ($candidate['score_breakdown']['applicable_weight'] ?? 0), 2);
            $candidate['evidence_freshness'] = $observedAt;
            $opportunities[] = $candidate;
        }

        usort($opportunities, fn (array $a, array $b): int => [$b['score'], (int) ($b['volume'] ?? 0)] <=> [$a['score'], (int) ($a['volume'] ?? 0)]);

        DB::transaction(function () use ($opportunities, $report, $tenantId, $locationId): void {
            $this->persist($opportunities, $this->businessKey($report), $tenantId, $locationId, null, $report);

            // Each row is versioned on its own, so answering one question does not make another
            // prepared profile change stale.
            foreach ($opportunities as $row) {
                GrowthOpportunity::query()
                    ->where('location_id', $locationId)
                    ->where('tenant_id', $tenantId)
                    ->where('opportunity_key', $row['opportunity_key'])
                    ->update(['snapshot_id' => hash('sha256', json_encode([$row['opportunity_key'], $row['title'], $row['lifecycle_state'], $row['keyword_cluster']], JSON_THROW_ON_ERROR))]);
            }

            // What monitoring no longer finds is resolved, and kept as history.
            GrowthOpportunity::query()
                ->where('location_id', $locationId)
                ->where('tenant_id', $tenantId)
                ->whereNull('superseded_at')
                ->whereNotNull('evidence->monitor')
                ->whereNotIn('opportunity_key', array_column($opportunities, 'opportunity_key'))
                ->update(['superseded_at' => now()]);
        });

        return $opportunities;
    }

    /**
     * A stable identifier for one complete opportunity snapshot. Every report
     * generation stores this exact snapshot, so HTML, JSON, persistence and
     * future actions all reference the same version.
     *
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function snapshotId(ProspectReport $report, array $opportunities): string
    {
        $payload = [
            'report_uuid' => (string) $report->uuid,
            'rules_version' => self::RULES_VERSION,
            'evidence_fingerprint' => $this->evidenceFingerprint($report),
            'opportunities' => collect($opportunities)
                ->map(fn (array $row): array => [
                    'opportunity_key' => $row['opportunity_key'] ?? null,
                    'type' => $row['type'] ?? null,
                    'offering_key' => $row['offering_key'] ?? null,
                    'score' => $row['score'] ?? null,
                    'priority' => $row['priority'] ?? null,
                    'lifecycle_state' => $row['lifecycle_state'] ?? null,
                ])
                ->values()
                ->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function evidenceFingerprint(ProspectReport $report): string
    {
        $fields = [
            'search_demand' => $report->search_demand,
            'service_inventory' => $report->service_inventory,
            'competitor_intelligence' => $report->competitor_intelligence,
            'opportunities' => $report->opportunities,
            'source_comparison' => $report->source_comparison,
            'website_evidence' => $report->website_evidence,
            'category' => $report->category,
        ];

        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Compose opportunities from evidence, apply eligibility, score, and persist.
     *
     * @return array<int, array<string, mixed>>
     */
    private function compose(
        ProspectReport $report,
        string $businessKey,
        Collection $decisions,
        ?int $tenantId,
        ?int $locationId,
        ?string $teamId,
        bool $persist,
    ): array {
        $candidates = [
            ...$this->weakVisibilityOpportunities($report),
            ...$this->unmeasuredOfferingOpportunities($report),
            ...$this->unconfirmedServiceOpportunities($report, $decisions),
            ...$this->profileImprovementOpportunities($report),
            ...$this->websiteGapOpportunities($report),
            ...$this->strongPerformerOpportunities($report),
            ...$this->inconsistencyOpportunities($report),
        ];
        $candidates = $this->dedupeCandidates($candidates);

        $opportunities = [];

        foreach ($candidates as $candidate) {
            if (! $this->eligible($candidate)) {
                continue;
            }

            $candidate['opportunity_key'] = $this->opportunityKey($candidate);
            [$candidate['score'], $candidate['score_breakdown'], $candidate['missing_factors']] = $this->score($candidate);
            $candidate['priority'] = $this->priority($candidate['score']);
            $candidate['confidence'] = $this->confidence($candidate);
            $candidate['lifecycle_state'] = $this->lifecycleState($candidate, $decisions);
            $candidate['evidence_coverage'] = round((float) ($candidate['score_breakdown']['applicable_weight'] ?? 0), 2);
            $candidate['recommendation_class'] = self::recommendationClass($candidate);
            $candidate['opportunity_category'] = $this->opportunityCategory($candidate['type']);
            $candidate['detected_at'] = now()->toIso8601String();
            $candidate['evidence_freshness'] = $this->evidenceFreshness($candidate, $report);
            $opportunities[] = $candidate;
        }

        $opportunities = collect($opportunities)
            ->sortBy(fn (array $row): array => [
                self::CATEGORY_ORDER[$row['opportunity_category']] ?? 99,
                -($row['score'] ?? 0),
            ])
            ->values()
            ->all();
        if ($persist) {
            $this->persist($opportunities, $businessKey, $tenantId, $locationId, $teamId, $report);
        }

        return $opportunities;
    }

    /**
     * Collapse candidates that describe the same service with different
     * casing into one identity. Different opportunity types remain distinct
     * because they represent different work.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function dedupeCandidates(array $candidates): array
    {
        $seen = [];
        $deduped = [];

        foreach ($candidates as $candidate) {
            $offering = (string) ($candidate['offering'] ?? '');
            $key = (string) ($candidate['type'] ?? '').'|'.($offering === '' ? '' : ServiceIdentity::canonical($offering));

            if ($offering !== '' && isset($seen[$key])) {
                continue;
            }

            if ($offering !== '') {
                $seen[$key] = true;
            }
            $deduped[] = $candidate;
        }

        return $deduped;
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function persist(
        array $opportunities,
        string $businessKey,
        ?int $tenantId,
        ?int $locationId,
        ?string $teamId,
        ProspectReport $report,
    ): void {
        $snapshotId = $this->snapshotId($report, $opportunities);
        $evidenceFingerprint = $this->evidenceFingerprint($report);
        $savedIds = [];

        foreach ($opportunities as $opportunity) {
            $row = GrowthOpportunity::query()->firstOrNew([
                'business_key' => $businessKey,
                'opportunity_key' => $opportunity['opportunity_key'],
                'scope_key' => $this->persistenceScopeKey($businessKey, $tenantId, $locationId, $teamId, $report),
            ]);
            $row->fill([
                'uuid' => $row->exists ? $row->uuid : (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'location_id' => $locationId,
                'scope_key' => $this->persistenceScopeKey($businessKey, $tenantId, $locationId, $teamId, $report),
                'prospect_report_id' => $report->getKey(),
                'snapshot_id' => $snapshotId,
                'rules_version' => self::RULES_VERSION,
                'generated_at' => now(),
                'evidence_fingerprint' => $evidenceFingerprint,
                'type' => $opportunity['type'],
                'opportunity_category' => $opportunity['opportunity_category'] ?? null,
                'offering' => $opportunity['offering'] ?? null,
                'keyword_cluster' => $opportunity['keyword_cluster'] ?? null,
                'title' => $opportunity['title'],
                'summary' => $opportunity['summary'],
                'why_it_matters' => $opportunity['why_it_matters'] ?? null,
                'evidence' => $opportunity['evidence'],
                'score' => $opportunity['score'],
                'score_breakdown' => $opportunity['score_breakdown'],
                'confidence' => $opportunity['confidence'],
                'priority' => $opportunity['priority'],
                'evidence_coverage' => $opportunity['evidence_coverage'] ?? null,
                'recommended_improvement' => $opportunity['recommended_improvement'] ?? null,
                'owner_involvement' => $opportunity['owner_involvement'] ?? null,
                'future_action' => $opportunity['future_action'] ?? null,
                'success_measurement' => $opportunity['success_measurement'] ?? null,
                'lifecycle_state' => $opportunity['lifecycle_state'],
                'detected_at' => $row->exists && $row->superseded_at === null ? $row->detected_at : now(),
                'evidence_freshness_at' => now()->parse($opportunity['evidence_freshness']),
                'superseded_at' => null,
            ])->save();
            $savedIds[] = (int) $row->getKey();
        }

        $this->supersedeServiceDuplicates($savedIds, $businessKey, $tenantId, $locationId, $teamId, $report);
    }

    /**
     * Mark older active rows for the same scoped service identity as
     * superseded. This cleans up historical rows that were persisted before
     * service identity normalization and keeps one authoritative row per
     * service and opportunity type.
     *
     * @param  array<int, int>  $savedIds
     */
    private function supersedeServiceDuplicates(
        array $savedIds,
        string $businessKey,
        ?int $tenantId,
        ?int $locationId,
        ?string $teamId,
        ProspectReport $report,
    ): void {
        if ($savedIds === []) {
            return;
        }

        $rows = GrowthOpportunity::query()
            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
            ->when($locationId === null && $tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($locationId === null && $tenantId === null && $teamId !== null, fn ($query) => $query->where('scope_key', 'team:'.$teamId))
            ->whereNull('superseded_at')
            ->whereIn('id', $savedIds)
            ->get();

        foreach ($rows as $row) {
            if (! filled($row->offering)) {
                continue;
            }

            GrowthOpportunity::query()
                ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
                ->when($locationId === null && $tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->when($locationId === null && $tenantId === null && $teamId !== null, fn ($query) => $query->where('scope_key', 'team:'.$teamId))
                ->where('type', $row->type)
                ->whereNull('superseded_at')
                ->where('id', '!=', $row->getKey())
                ->whereRaw('LOWER(TRIM(offering)) = ?', [ServiceIdentity::canonical((string) $row->offering)])
                ->update(['superseded_at' => now()]);
        }
    }

    /**
     * Confirmed service with a measured visibility gap, including offering-
     * specific competitor gaps already reconciled by CompetitorIntelligence.
     *
     * @return array<int, array<string, mixed>>
     */
    private function weakVisibilityOpportunities(ProspectReport $report): array
    {
        $demand = $this->keywordDemand($report);
        $gaps = collect((array) data_get($report->competitor_intelligence, 'gap_opportunities', []));

        return $gaps
            ->map(function (array $gap) use ($demand, $report): ?array {
                $offering = trim((string) ($gap['offering'] ?? ''));

                if ($offering === '') {
                    return null;
                }

                $cluster = $this->clusterForOffering($report, $demand, $offering, (string) ($gap['strongest_keyword'] ?? ''));
                $topThree = is_numeric($gap['target_top_three_share'] ?? null) ? (float) $gap['target_top_three_share'] : null;
                $visibilityGap = $topThree === null ? null : (int) round(max(0, min(100, (1 - ($topThree / 100)) * 100)));
                $competitorShare = is_numeric($gap['competitor_top_three_share'] ?? null) ? (float) $gap['competitor_top_three_share'] : null;

                return [
                    'type' => self::TYPE_COMPETITOR_GAP,
                    'offering' => $offering,
                    'offering_key' => (string) ($gap['offering_id'] ?? $this->offeringKey($offering)),
                    'keyword_cluster' => $cluster,
                    'title' => 'Improve visibility for '.$offering,
                    'summary' => trim((string) ($gap['action'] ?? '')),
                    'why_it_matters' => $this->visibilityWhy($offering, $cluster, $topThree, $competitorShare),
                    'evidence' => [
                        'offering' => $offering,
                        'strongest_keyword' => $gap['strongest_keyword'] ?? null,
                        'strongest_competitor' => $gap['strongest_competitor'] ?? null,
                        'target_top_three_share' => $topThree,
                        'competitor_top_three_share' => $competitorShare,
                        'gaps' => (array) ($gap['gaps'] ?? []),
                        'measurement_status' => $gap['measurement_status'] ?? 'measured',
                    ],
                    'service_evidence' => $this->serviceMapping($report, $offering),
                    'factors' => [
                        'business_relevance' => 100,
                        'local_demand' => $cluster['demand_score'] ?? null,
                        'commercial_intent' => $cluster['intent_score'] ?? null,
                        'job_value' => $this->jobValue($report, $offering),
                        'visibility_gap' => $visibilityGap,
                        'feasibility' => 85,
                    ],
                    'recommended_improvement' => 'Investigate and prepare improvements that strengthen this confirmed service for the measured search.',
                    'owner_involvement' => 'approval',
                    'future_action' => [
                        'type' => 'monitor_geo_performance',
                        'description' => 'Re-measure the strongest keyword and prepare an eligible profile or content improvement for owner approval.',
                    ],
                    'success_measurement' => [
                        'Re-measure the same keyword from the same points and compare the top-three share over time.',
                    ],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * A confirmed service with no ranking measurement yet is a research need,
     * never a confirmation request. The owner is not asked whether it is offered.
     *
     * @return array<int, array<string, mixed>>
     */
    private function unmeasuredOfferingOpportunities(ProspectReport $report): array
    {
        $demand = $this->keywordDemand($report);
        $unmeasured = collect((array) data_get($report->competitor_intelligence, 'unmeasured_offerings', []));

        return $unmeasured
            ->map(function (array $item) use ($demand, $report): ?array {
                $offering = trim((string) ($item['offering'] ?? ''));

                if ($offering === '') {
                    return null;
                }

                $cluster = $this->clusterForOffering($report, $demand, $offering);

                return [
                    'type' => self::TYPE_UNMEASURED_OFFERING,
                    'offering' => $offering,
                    'offering_key' => (string) ($item['offering_id'] ?? $this->offeringKey($offering)),
                    'keyword_cluster' => $cluster,
                    'title' => 'Measure visibility for '.$offering,
                    'summary' => $offering.' is confirmed on the business profile but has no ranking measurement yet.',
                    'why_it_matters' => 'Without a measurement, Greplio cannot tell whether this service is visible to nearby customers or where to improve.',
                    'evidence' => [
                        'offering' => $offering,
                        'measurement' => $item['measurement'] ?? 'lacking_keyword_evidence',
                        'service_mapping' => $this->serviceMapping($report, $offering),
                    ],
                    'service_evidence' => $this->serviceMapping($report, $offering),
                    'factors' => [
                        'business_relevance' => 100,
                        'local_demand' => $cluster['demand_score'] ?? null,
                        'commercial_intent' => $cluster['intent_score'] ?? null,
                        'job_value' => $this->jobValue($report, $offering),
                        'visibility_gap' => null,
                        'feasibility' => 60,
                    ],
                    'recommended_improvement' => 'Schedule a bounded geographic ranking measurement for this confirmed service.',
                    'owner_involvement' => 'none',
                    'future_action' => [
                        'type' => 'measure_untracked_keyword',
                        'description' => 'Run a bounded Google Maps coordinate scan for the most relevant keyword for this service.',
                    ],
                    'success_measurement' => [
                        'A valid sampled ranking measurement exists for this service and is shown on the next report.',
                    ],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Relevant demand for a service the business has not been confirmed to offer.
     *
     * @return array<int, array<string, mixed>>
     */
    private function unconfirmedServiceOpportunities(ProspectReport $report, Collection $decisions): array
    {
        $inventory = (array) $report->service_inventory;
        $candidates = collect((array) ($inventory['candidate_offerings'] ?? []));
        $demand = collect((array) data_get($report->search_demand, 'acquisition_keywords', []))
            ->merge(collect((array) data_get($report->search_demand, 'keywords', [])))
            ->filter(fn (array $row): bool => (bool) ($row['requires_confirmation'] ?? false));

        $offerings = $candidates
            ->map(function (array $service): array {
                $name = (string) ($service['name'] ?? '');
                $display = $name === '' ? '' : ServiceIdentity::display($name);

                return [
                    'offering' => $display,
                    'offering_key' => $display === '' ? '' : $this->offeringKey($display),
                    'status' => $service['status'] ?? 'possible_confirmation',
                    'evidence' => (array) ($service['evidence'] ?? []),
                ];
            })
            ->filter(fn (array $row): bool => $row['offering'] !== '' && $row['offering_key'] !== '')
            ->values()
            ->all();

        $byName = collect($offerings)->keyBy(fn (array $row): string => ServiceIdentity::canonical((string) $row['offering']));

        foreach ($demand as $row) {
            $name = $this->offeringNameFromKeyword((string) ($row['keyword'] ?? ''), $report);
            $display = $name === '' ? '' : ServiceIdentity::display($name);
            $key = ServiceIdentity::canonical($display);

            if ($display !== '' && ! $byName->has($key)) {
                $offerings[] = [
                    'offering' => $display,
                    'offering_key' => $this->offeringKey($display),
                    'status' => 'market_opportunity',
                    'evidence' => ['search_demand'],
                ];
                $byName[$key] = true;
            }
        }

        return collect($offerings)
            ->map(function (array $offering) use ($report, $decisions): ?array {
                $name = ServiceIdentity::display((string) $offering['offering']);
                $decision = $this->decisionFor($decisions, 'service', $name);
                $cluster = $this->clusterForOffering($report, $this->keywordDemand($report), $name);
                $demandScore = $cluster['demand_score'] ?? null;

                return [
                    'type' => self::TYPE_UNCONFIRMED_SERVICE,
                    'offering' => $name,
                    'offering_key' => (string) $offering['offering_key'],
                    'keyword_cluster' => $cluster,
                    'title' => $decision?->confirmsService() === true
                        ? 'Add '.$name
                        : 'Check whether you offer '.$name,
                    'summary' => $decision?->confirmsService() === true
                        ? 'Confirmed service missing from the Google profile.'
                        : $this->unconfirmedSummary($name, $cluster),
                    'why_it_matters' => $this->unconfirmedWhy($name, $cluster),
                    'evidence' => [
                        'offering' => $name,
                        'source' => (array) $offering['evidence'],
                        'status' => $offering['status'],
                        'decision' => $decision?->decision,
                    ],
                    'service_evidence' => [
                        'offered' => $decision
                            ? ($decision->confirmsService() ? 'confirmed' : ($decision->declinesService() ? 'unavailable' : 'unknown'))
                            : 'unknown',
                    ],
                    'factors' => [
                        'business_relevance' => $decision?->declinesService() === true ? 0 : ($decision?->confirmsService() === true ? 100 : 45),
                        'local_demand' => $demandScore,
                        'commercial_intent' => $cluster['intent_score'] ?? null,
                        'job_value' => $this->jobValue($report, $name),
                        'visibility_gap' => null,
                        'feasibility' => 45,
                    ],
                    'recommended_improvement' => $decision?->confirmsService() === true
                        ? 'The owner confirmed this service; prepare it for the profile and measure its visibility.'
                        : 'Ask the owner only once whether this service is offered before recommending representation.',
                    'owner_involvement' => 'service_confirmation',
                    'future_action' => [
                        'type' => 'add_eligible_missing_service',
                        'description' => 'After confirmation, prepare an exact service entry and measurement plan for approval.',
                    ],
                    'success_measurement' => [
                        'Owner decision recorded and, when confirmed, a ranking measurement scheduled.',
                    ],
                ];
            })
            ->filter(fn (?array $row): bool => $row !== null && ($row['keyword_cluster']['demand_score'] ?? null) !== null)
            ->values()
            ->all();
    }

    /**
     * Existing deterministic profile opportunities become engine opportunities.
     *
     * @return array<int, array<string, mixed>>
     */
    private function profileImprovementOpportunities(ProspectReport $report): array
    {
        return collect((array) $report->opportunities)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['title'] ?? $row['field'] ?? null))
            ->map(fn (array $row): array => [
                'type' => self::TYPE_PROFILE_IMPROVEMENT,
                'offering' => null,
                'offering_key' => 'profile:'.((string) ($row['field'] ?? $this->offeringKey((string) ($row['title'] ?? '')))),
                'keyword_cluster' => null,
                'title' => (string) ($row['title'] ?? $row['field']),
                'summary' => trim((string) ($row['observed'] ?? $row['comparison'] ?? $row['why_it_matters'] ?? '')),
                'why_it_matters' => (string) ($row['why_it_matters'] ?? ''),
                'evidence' => [
                    'field' => $row['field'] ?? null,
                    'observed' => $row['observed'] ?? null,
                    'proposed' => $row['improvement'] ?? null,
                    'source' => $row['source'] ?? 'public_google',
                ],
                'service_evidence' => null,
                'factors' => [
                    'business_relevance' => 90,
                    'local_demand' => null,
                    'commercial_intent' => null,
                    'job_value' => null,
                    'visibility_gap' => null,
                    'feasibility' => 65,
                ],
                'recommended_improvement' => (string) ($row['improvement'] ?? 'Prepare the exact profile change for owner approval.'),
                'owner_involvement' => (bool) ($row['requires_confirmation'] ?? false) ? 'additional_info' : 'approval',
                'future_action' => [
                    'type' => 'profile_update',
                    'description' => 'Prepare the exact profile change for owner approval (Package 05).',
                ],
                'success_measurement' => [
                    'The profile field is corrected and verified after publication.',
                ],
            ])
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * Confirmed services poorly represented on the business website.
     *
     * @return array<int, array<string, mixed>>
     */
    private function websiteGapOpportunities(ProspectReport $report): array
    {
        $website = mb_strtolower(trim($this->websiteText($report)));

        if ($website === '') {
            return [];
        }

        return collect((array) ($report->service_inventory['confirmed_offerings'] ?? []))
            ->filter(fn (array $service): bool => filled($service['name'] ?? null)
                && ! str_contains($website, mb_strtolower((string) $service['name'])))
            ->take(3)
            ->map(fn (array $service): array => [
                'type' => self::TYPE_WEBSITE_GAP,
                'offering' => (string) $service['name'],
                'offering_key' => (string) ($service['id'] ?? $this->offeringKey((string) $service['name'])),
                'keyword_cluster' => null,
                'title' => 'Add '.(string) $service['name'].' to your website',
                'summary' => 'This confirmed service is listed on Google but was not found on the website Greplio reviewed.',
                'why_it_matters' => 'A clear website page for each real service helps customers confirm it and helps Greplio prepare stronger content.',
                'evidence' => [
                    'offering' => (string) $service['name'],
                    'service_mapping' => $this->serviceMapping($report, (string) $service['name']),
                ],
                'service_evidence' => $this->serviceMapping($report, (string) $service['name']),
                'factors' => [
                    'business_relevance' => 100,
                    'local_demand' => null,
                    'commercial_intent' => 60,
                    'job_value' => $this->jobValue($report, (string) $service['name']),
                    'visibility_gap' => null,
                    'feasibility' => 50,
                ],
                'recommended_improvement' => 'Plan a simple, factual website section for this service.',
                'owner_involvement' => 'additional_info',
                'future_action' => [
                    'type' => 'plan_website_article',
                    'description' => 'Prepare a website page or article outline for owner review.',
                ],
                'success_measurement' => [
                    'The service appears on the website and is verifiable on the next website check.',
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * Confirmed services that are already performing well are monitoring
     * opportunities, never sales filler.
     *
     * @return array<int, array<string, mixed>>
     */
    private function strongPerformerOpportunities(ProspectReport $report): array
    {
        return collect((array) data_get($report->competitor_intelligence, 'strengths', []))
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['offering'] ?? null))
            ->map(fn (array $row): array => [
                'type' => self::TYPE_STRONG_PERFORMER,
                'offering' => (string) $row['offering'],
                'offering_key' => (string) ($row['offering_id'] ?? $this->offeringKey((string) $row['offering'])),
                'keyword_cluster' => null,
                'title' => 'Keep monitoring '.(string) $row['offering'],
                'summary' => (string) ($row['reading'] ?? $row['reason'] ?? ''),
                'why_it_matters' => 'This service is working well now; regular re-measurement protects that position.',
                'evidence' => ['offering' => (string) $row['offering'], 'reading' => $row['reading'] ?? null],
                'service_evidence' => $this->serviceMapping($report, (string) $row['offering']),
                'factors' => [
                    'business_relevance' => 100,
                    'local_demand' => null,
                    'commercial_intent' => 70,
                    'job_value' => $this->jobValue($report, (string) $row['offering']),
                    'visibility_gap' => 0,
                    'feasibility' => 80,
                ],
                'recommended_improvement' => 'No change needed; re-measure on the recurring schedule.',
                'owner_involvement' => 'none',
                'future_action' => [
                    'type' => 'monitor_geo_performance',
                    'description' => 'Re-measure on the configured recurring schedule.',
                ],
                'success_measurement' => [
                    'Comparable ranking measurements remain available over time.',
                ],
            ])
            ->take(2)
            ->values()
            ->all();
    }

    /**
     * Business information inconsistencies between authorized and public
     * observations are surfaced factually, without claiming a cause.
     *
     * @return array<int, array<string, mixed>>
     */
    private function inconsistencyOpportunities(ProspectReport $report): array
    {
        $comparison = (array) $report->source_comparison;

        if ($comparison === []) {
            return [];
        }

        $opportunities = [];

        foreach (['primary_phone' => 'Phone number', 'website' => 'Website'] as $field => $label) {
            $profile = data_get($comparison, 'profile.'.$field);
            $public = data_get($comparison, 'public.'.$field);

            if (! is_string($profile) || ! is_string($public) || $profile === '' || $public === '') {
                continue;
            }

            if (mb_strtolower(trim($profile)) === mb_strtolower(trim($public))) {
                continue;
            }

            $opportunities[] = [
                'type' => self::TYPE_INCONSISTENCY,
                'offering' => null,
                'offering_key' => 'inconsistency:'.$field,
                'keyword_cluster' => null,
                'title' => $label.' differs between sources',
                'summary' => 'The authorized profile and the public listing show different '.mb_strtolower($label).' values.',
                'why_it_matters' => 'Customers should see the same '.mb_strtolower($label).' everywhere they find the business.',
                'evidence' => [
                    'field' => $field,
                    'profile_value' => $profile,
                    'public_value' => $public,
                ],
                'service_evidence' => null,
                'factors' => [
                    'business_relevance' => 95,
                    'local_demand' => null,
                    'commercial_intent' => null,
                    'job_value' => null,
                    'visibility_gap' => null,
                    'feasibility' => 60,
                ],
                'recommended_improvement' => 'Confirm the correct '.mb_strtolower($label).' and prepare the correction for approval.',
                'owner_involvement' => 'additional_info',
                'future_action' => [
                    'type' => 'profile_update',
                    'description' => 'Prepare the correct '.$label.' for owner approval.',
                ],
                'success_measurement' => [
                    'Both sources show the same confirmed '.mb_strtolower($label).'.',
                ],
            ];
        }

        return $opportunities;
    }

    /**
     * Hard eligibility rules applied independently of score.
     *
     * @param  array<string, mixed>  $opportunity
     */
    private function eligible(array $opportunity): bool
    {
        $factors = (array) ($opportunity['factors'] ?? []);

        if (($factors['business_relevance'] ?? null) === 0) {
            return false;
        }

        if ($opportunity['type'] === self::TYPE_UNCONFIRMED_SERVICE
            && ($opportunity['keyword_cluster']['demand_score'] ?? null) === null) {
            return false;
        }

        if ($opportunity['type'] === self::TYPE_UNCONFIRMED_SERVICE
            && ($opportunity['evidence']['decision'] ?? null) === GrowthOpportunityDecision::NO) {
            return false;
        }

        return true;
    }

    /**
     * Transparent weighted score with missing factors excluded from the
     * denominator and recorded as a coverage limitation, never zeroed.
     *
     * @param  array<string, mixed>  $opportunity
     * @return array{0: float, 1: array<string, mixed>, 2: array<int, string>}
     */
    private function score(array $opportunity): array
    {
        $factors = (array) ($opportunity['factors'] ?? []);
        $weighted = 0.0;
        $weightTotal = 0.0;
        $breakdown = [];
        $missing = [];

        foreach (self::WEIGHTS as $factor => $weight) {
            $value = $factors[$factor] ?? null;
            $breakdown[$factor] = is_numeric($value) ? (float) $value : null;

            if (! is_numeric($value)) {
                $missing[] = $factor;

                continue;
            }

            $weighted += max(0, min(100, (float) $value)) * $weight;
            $weightTotal += $weight;
        }

        $raw = $weightTotal > 0 ? round($weighted / $weightTotal, 1) : 0.0;
        $scoreBreakdown = [
            'factors' => $breakdown,
            'weights' => self::WEIGHTS,
            'weighted_total' => round($weighted, 1),
            'applicable_weight' => round($weightTotal, 2),
            'missing_factors' => $missing,
            'raw_score' => $raw,
            'methodology' => 'Weighted average of available normalized factors; missing factors are excluded and lower confidence.',
        ];

        return [$raw, $scoreBreakdown, $missing];
    }

    private function priority(float $score): string
    {
        return match (true) {
            $score >= 80 => 'high',
            $score >= 60 => 'medium',
            default => 'low',
        };
    }

    /**
     * Incomplete evidence must lower confidence even when the partial score is
     * high.
     *
     * @param  array<string, mixed>  $opportunity
     */
    private function confidence(array $opportunity): int
    {
        $missing = count((array) ($opportunity['missing_factors'] ?? []));
        $base = match (true) {
            $missing === 0 => 90,
            $missing <= 2 => 75,
            $missing <= 4 => 55,
            default => 35,
        };

        if ($opportunity['type'] === self::TYPE_UNCONFIRMED_SERVICE) {
            $base = min($base, 50);
        }

        if (($opportunity['evidence']['decision'] ?? null) === GrowthOpportunityDecision::UNSURE) {
            $base = min($base, 40);
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function lifecycleState(array $opportunity, Collection $decisions): string
    {
        if ($opportunity['type'] === self::TYPE_UNCONFIRMED_SERVICE) {
            $decision = $this->decisionFor($decisions, 'service', (string) ($opportunity['offering'] ?? ''));

            return match (true) {
                $decision?->declinesService() === true => 'declined',
                $decision?->confirmsService() === true => 'confirmed',
                $decision?->isDeferred() === true => 'deferred',
                default => 'detected',
            };
        }

        return 'detected';
    }

    /**
     * The single customer-facing classification used by the executive summary,
     * specialist sections and 30-day plan. It is derived from the opportunity
     * type and lifecycle, never from model wording.
     *
     * @param  array<string, mixed>  $opportunity
     */
    public static function recommendationClass(array $opportunity): string
    {
        if ($opportunity['type'] === self::TYPE_UNCONFIRMED_SERVICE) {
            return match ($opportunity['lifecycle_state'] ?? 'detected') {
                'confirmed' => 'confirmed_actionable',
                'deferred' => 'deferred',
                'declined' => 'declined',
                default => 'owner_confirmation_required',
            };
        }

        if ($opportunity['type'] === self::TYPE_UNMEASURED_OFFERING) {
            return 'measurement_required';
        }

        if ($opportunity['type'] === self::TYPE_STRONG_PERFORMER) {
            return 'existing_strength';
        }

        if ($opportunity['type'] === self::TYPE_INCONSISTENCY) {
            return 'investigation';
        }

        if (($opportunity['evidence_coverage'] ?? null) !== null
            && (float) $opportunity['evidence_coverage'] < 0.35
            && ($opportunity['type'] === self::TYPE_PROFILE_IMPROVEMENT || $opportunity['type'] === self::TYPE_WEBSITE_GAP)) {
            return 'insufficient_evidence';
        }

        return 'confirmed_actionable';
    }

    /**
     * Recompute the customer-facing buckets from the full opportunity list.
     *
     * This is the single eligibility model used by fresh generation and by
     * legacy report reconciliation. It classifies rows that were persisted
     * before recommendation_class existed and ensures a strength, declined or
     * deferred row can never become a leading actionable priority.
     *
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array{priorities: array<int, array<string, mixed>>, questions: array<int, array<string, mixed>>, prepared: array<int, array<string, mixed>>, working: array<int, array<string, mixed>>, additional: array<int, array<string, mixed>>}
     */
    public static function selectOpportunities(array $opportunities): array
    {
        $rows = collect($opportunities)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(function (array $row): array {
                $row['recommendation_class'] = (string) ($row['recommendation_class'] ?? self::recommendationClass($row));

                return $row;
            })
            ->values();

        $actionable = ['confirmed_actionable', 'measurement_required'];
        $priorities = $rows
            ->filter(fn (array $row): bool => in_array($row['recommendation_class'], $actionable, true))
            ->take(3)
            ->values();
        $priorityKeys = $priorities->pluck('opportunity_key')->map(fn ($key): string => (string) $key)->all();

        $questions = $rows
            ->filter(fn (array $row): bool => $row['recommendation_class'] === 'owner_confirmation_required')
            ->take(3)
            ->values();

        $preparedTypes = [self::TYPE_PROFILE_IMPROVEMENT, self::TYPE_WEBSITE_GAP, self::TYPE_INCONSISTENCY];
        $prepared = $rows
            ->filter(fn (array $row): bool => in_array($row['type'] ?? null, $preparedTypes, true)
                && in_array($row['recommendation_class'], ['confirmed_actionable', 'investigation'], true)
                && ! in_array((string) ($row['opportunity_key'] ?? ''), $priorityKeys, true))
            ->take(3)
            ->values();

        $working = $rows
            ->filter(fn (array $row): bool => $row['recommendation_class'] === 'existing_strength')
            ->take(2)
            ->values();

        $highlightedKeys = collect([...$priorities, ...$questions, ...$prepared, ...$working])
            ->pluck('opportunity_key')
            ->map(fn ($key): string => (string) $key);
        $additional = $rows
            ->filter(fn (array $row): bool => ! $highlightedKeys->contains((string) ($row['opportunity_key'] ?? '')))
            ->take(6)
            ->values();

        return [
            'priorities' => $priorities->all(),
            'questions' => $questions->all(),
            'prepared' => $prepared->all(),
            'working' => $working->all(),
            'additional' => $additional->all(),
        ];
    }

    /**
     * Reconcile a persisted opportunity snapshot with the current presentation
     * rules without touching its historical measurements or evidence.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public function reconcilePresentation(array $output, ?ProspectReport $report = null): array
    {
        $opportunities = (array) ($output['opportunities'] ?? []);

        if ($opportunities === []) {
            return $output;
        }

        $buckets = self::selectOpportunities($opportunities);
        $priorities = collect($buckets['priorities']);
        $questions = collect($buckets['questions']);
        $working = collect($buckets['working']);

        return [
            ...$output,
            ...$buckets,
            'conclusion' => $this->conclusion($priorities, $questions, $working, $report),
            'summary' => [
                'total' => count($opportunities),
                'high' => collect($opportunities)->where('priority', 'high')->count(),
                'medium' => collect($opportunities)->where('priority', 'medium')->count(),
                'low' => collect($opportunities)->where('priority', 'low')->count(),
                'decisions' => (int) ($output['summary']['decisions'] ?? 0),
            ],
        ];
    }

    /**
     * Build the customer-facing hierarchy from the scored opportunities.
     *
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array<string, mixed>
     */
    private function present(array $opportunities, Collection $decisions, ProspectReport $report): array
    {
        $buckets = self::selectOpportunities($opportunities);
        $priorities = collect($buckets['priorities']);
        $questions = collect($buckets['questions']);
        $working = collect($buckets['working']);

        return [
            ...$buckets,
            'conclusion' => $this->conclusion($priorities, $questions, $working, $report),
            'summary' => [
                'total' => count($opportunities),
                'high' => collect($opportunities)->where('priority', 'high')->count(),
                'medium' => collect($opportunities)->where('priority', 'medium')->count(),
                'low' => collect($opportunities)->where('priority', 'low')->count(),
                'decisions' => $decisions->count(),
            ],
        ];
    }

    private function conclusion(Collection $priorities, Collection $questions, Collection $working, ?ProspectReport $report): array
    {
        $name = trim((string) $report?->business_name) ?: 'your business';
        $lead = $priorities->isNotEmpty()
            ? 'I found '.$priorities->count().' '.Str::plural('opportunity', $priorities->count()).' worth acting on first for '.$name.'.'
            : 'I found no high-confidence growth opportunity that requires a decision right now for '.$name.'.';

        $need = $questions->isNotEmpty()
            ? ' I have '.$questions->count().' '.Str::plural('question', $questions->count()).' that only you can answer.'
            : '';

        $protect = $working->isNotEmpty()
            ? ' '.$working->count().' '.Str::plural('area', $working->count()).' are already working and will be monitored.'
            : '';

        return [
            'headline' => trim($lead.$need.$protect),
            'top' => $priorities->map(fn (array $row): string => (string) $row['title'])->values()->all(),
            'question_count' => $questions->count(),
            'working_count' => $working->count(),
        ];
    }

    /**
     * @return Collection<int, GrowthOpportunityDecision>
     */
    public function decisionState(
        ProspectReport $report,
        ?string $teamId = null,
        ?int $tenantId = null,
        ?int $locationId = null,
    ): Collection {
        $scopeKey = $this->scopeKey($teamId, $tenantId, $locationId);

        if ($scopeKey === null) {
            return new Collection;
        }

        return GrowthOpportunityDecision::query()
            ->where('scope_key', $scopeKey)
            ->where('business_key', $this->businessKey($report))
            ->whereNull('superseded_at')
            ->get();
    }

    /**
     * Move pre-claim service decisions recorded against the temporary
     * bundle.social team onto the claimed tenant location so they are never
     * lost when the anonymous free audit is converted into a managed account.
     */
    public function adoptTeamDecisions(
        ProspectReport $report,
        string $teamId,
        int $tenantId,
        int $locationId,
    ): int {
        $teamScope = 'team:'.$teamId;
        $locationScope = 'location:'.$locationId;
        $businessKey = $this->businessKey($report);
        $adopted = 0;

        $rows = GrowthOpportunityDecision::query()
            ->where('scope_key', $teamScope)
            ->where('business_key', $businessKey)
            ->whereNull('superseded_at')
            ->get();

        foreach ($rows as $row) {
            GrowthOpportunityDecision::query()->updateOrCreate(
                [
                    'scope_key' => $locationScope,
                    'business_key' => $businessKey,
                    'subject_type' => $row->subject_type,
                    'subject_key' => $row->subject_key,
                ],
                [
                    'tenant_id' => $tenantId,
                    'location_id' => $locationId,
                    'team_id' => $teamId,
                    'decision' => $row->decision,
                    'availability' => $row->availability,
                    'note' => $row->note,
                    'decided_at' => $row->decided_at,
                    'follow_up_after' => $row->follow_up_after,
                    'superseded_at' => null,
                ],
            );
            $adopted++;
        }

        return $adopted;
    }

    /**
     * Record an owner decision that survives page refresh, logout and recurring
     * intelligence runs. Decisions are scoped to the connected account and the
     * exact business.
     *
     * @return array<string, mixed>
     */
    public function recordDecision(
        ProspectReport $report,
        string $subjectType,
        string $subjectKey,
        string $decision,
        ?string $availability = null,
        ?string $teamId = null,
        ?int $tenantId = null,
        ?int $locationId = null,
        ?string $note = null,
    ): array {
        $scopeKey = $this->scopeKey($teamId, $tenantId, $locationId);

        if ($scopeKey === null) {
            throw new ProspectIntelligenceException('decision_unauthorized', 'Owner decisions require an authorized connected account.');
        }

        $decision = in_array($decision, [
            GrowthOpportunityDecision::YES,
            GrowthOpportunityDecision::YES_247,
            GrowthOpportunityDecision::YES_BUSINESS_HOURS,
            GrowthOpportunityDecision::NO,
            GrowthOpportunityDecision::UNSURE,
            GrowthOpportunityDecision::ASK_LATER,
        ], true) ? $decision : GrowthOpportunityDecision::UNSURE;
        $availability = in_array($availability, ['24/7', 'business_hours'], true) ? $availability : null;
        $followUpAfter = $decision === GrowthOpportunityDecision::ASK_LATER
            ? now()->addDays(max(1, (int) config('services.prospect_intelligence.decision_follow_up_days', 30)))
            : null;

        $row = GrowthOpportunityDecision::query()->updateOrCreate(
            [
                'scope_key' => $scopeKey,
                'business_key' => $this->businessKey($report),
                'subject_type' => $subjectType,
                'subject_key' => $this->normalizeSubjectKey($subjectKey),
            ],
            [
                'tenant_id' => $tenantId,
                'location_id' => $locationId,
                'team_id' => $teamId,
                'decision' => $decision,
                'availability' => $availability,
                'note' => $note === null ? null : mb_substr($note, 0, 1000),
                'decided_at' => now(),
                'follow_up_after' => $followUpAfter,
                'corrected_at' => null,
                'superseded_at' => null,
            ],
        );

        return [
            'subject_type' => $row->subject_type,
            'subject_key' => $row->subject_key,
            'decision' => $row->decision,
            'availability' => $row->availability,
            'decided_at' => $row->decided_at?->toIso8601String(),
            'follow_up_after' => $row->follow_up_after?->toIso8601String(),
        ];
    }

    private function scopeKey(?string $teamId, ?int $tenantId, ?int $locationId): ?string
    {
        return match (true) {
            $locationId !== null => 'location:'.$locationId,
            $tenantId !== null => 'tenant:'.$tenantId,
            $teamId !== null => 'team:'.$teamId,
            default => null,
        };
    }

    private function businessKey(ProspectReport $report): string
    {
        $identity = $report->place_id !== null && $report->place_id !== ''
            ? 'place:'.$report->place_id
            : ($report->cid !== null && $report->cid !== ''
                ? 'cid:'.$report->cid
                : 'name:'.mb_strtolower(trim((string) $report->business_name)).'|'.mb_strtolower(trim((string) $report->address)));

        return hash('sha256', $identity);
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function opportunityKey(array $opportunity): string
    {
        $scope = (string) ($opportunity['type'] ?? '').'|'.(string) ($opportunity['offering_key'] ?? '').'|'.(string) ($opportunity['keyword_cluster']['key'] ?? '');

        return hash('sha256', $scope);
    }

    private function opportunityCategory(string $type): string
    {
        return match ($type) {
            self::TYPE_COMPETITOR_GAP, self::TYPE_SEASONAL, self::TYPE_CONTENT => 'market',
            self::TYPE_UNCONFIRMED_SERVICE => 'confirmation',
            self::TYPE_UNMEASURED_OFFERING => 'measurement',
            self::TYPE_PROFILE_IMPROVEMENT, self::TYPE_WEBSITE_GAP, self::TYPE_CATEGORY, self::TYPE_ATTRIBUTE => 'profile_completeness',
            self::TYPE_STRONG_PERFORMER => 'monitoring',
            self::TYPE_INCONSISTENCY => 'integrity',
            default => 'profile_completeness',
        };
    }

    private function persistenceScopeKey(
        string $businessKey,
        ?int $tenantId,
        ?int $locationId,
        ?string $teamId,
        ProspectReport $report,
    ): string {
        return match (true) {
            $locationId !== null => 'location:'.$locationId,
            $tenantId !== null => 'tenant:'.$tenantId,
            $teamId !== null => 'team:'.$teamId,
            default => 'report:'.$report->getKey().':'.$businessKey,
        };
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function keywordDemand(ProspectReport $report): Collection
    {
        return collect((array) data_get($report->search_demand, 'acquisition_keywords', []))
            ->merge(collect((array) data_get($report->search_demand, 'keywords', [])))
            ->filter(fn (array $row): bool => filled($row['keyword'] ?? null))
            ->keyBy(fn (array $row): string => mb_strtolower(trim((string) $row['keyword'])));
    }

    /**
     * @return array{key: string, label: string, keywords: array<int, string>, demand_score: ?int, intent_score: ?int, max_local_volume: ?int, search_volume_local: ?int, search_volume_national: ?int}
     */
    private function clusterForOffering(ProspectReport $report, Collection $demand, string $offering, string $fallbackKeyword = ''): array
    {
        $offeringKey = $this->offeringKey($offering);
        $mapped = collect((array) data_get($report->search_demand, 'service_keyword_intelligence.by_service', []));
        $keywords = $mapped
            ->filter(fn (array $row): bool => $this->offeringKey((string) ($row['offering'] ?? '')) === $offeringKey)
            ->flatMap(fn (array $row): array => array_values((array) ($row['keywords'] ?? [])))
            ->map(fn (string $keyword): string => mb_strtolower(trim($keyword)))
            ->filter(fn (string $keyword): bool => $keyword !== '' && $this->taxonomy->actionsCompatible($offering, $keyword))
            ->unique()
            ->values();

        if ($keywords->isEmpty() && $fallbackKeyword !== '') {
            $keywords->push(mb_strtolower(trim($fallbackKeyword)));
        }

        if ($keywords->isEmpty()) {
            $needle = $this->offeringTokens($offering);
            $keywords = $demand
                ->filter(fn (array $row): bool => $this->taxonomy->actionsCompatible($offering, (string) $row['keyword'])
                    && $this->keywordMentions((string) $row['keyword'], $needle))
                ->keys()
                ->values();
        }

        $rows = $keywords->map(fn (string $keyword): ?array => $demand->get($keyword))->filter();
        $volumes = $rows->map(fn (array $row): ?int => is_numeric($row['search_volume_local'] ?? null) ? (int) $row['search_volume_local'] : null)->filter();
        $demandScore = $volumes->isEmpty() ? null : $this->demandScore($volumes->max());

        return [
            'key' => $offeringKey,
            'label' => $offering,
            'keywords' => $keywords->all(),
            'demand_score' => $demandScore,
            'intent_score' => $this->intentScore($rows->pluck('intent')->filter()->all()),
            'max_local_volume' => $volumes->isEmpty() ? null : $volumes->max(),
            'search_volume_local' => $volumes->isEmpty() ? null : $volumes->max(),
            'search_volume_national' => $rows->map(fn (array $row): ?int => is_numeric($row['search_volume_national'] ?? null) ? (int) $row['search_volume_national'] : null)->filter()->max(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceMapping(ProspectReport $report, string $offering): array
    {
        $inventory = (array) $report->service_inventory;
        $confirmed = collect((array) ($inventory['confirmed_offerings'] ?? []))
            ->filter(fn (array $service): bool => $this->offeringKey((string) ($service['name'] ?? '')) === $this->offeringKey($offering));
        $candidate = collect((array) ($inventory['candidate_offerings'] ?? []))
            ->filter(fn (array $service): bool => $this->offeringKey((string) ($service['name'] ?? '')) === $this->offeringKey($offering));
        $listed = collect((array) ($inventory['existing_preserved'] ?? []))
            ->contains(fn (string $name): bool => $this->offeringKey($name) === $this->offeringKey($offering));

        return [
            'offered' => $confirmed->isNotEmpty() ? 'confirmed' : ($candidate->isNotEmpty() ? 'unknown' : 'unknown'),
            'profile_presence' => $listed || $confirmed->isNotEmpty() ? 'present' : 'unknown',
            'website_presence' => $this->websitePresence($report, $offering),
            'evidence' => $confirmed->isNotEmpty()
                ? array_values(array_unique($confirmed->flatMap(fn (array $service): array => (array) ($service['evidence'] ?? []))->all()))
                : array_values(array_unique($candidate->flatMap(fn (array $service): array => (array) ($service['evidence'] ?? []))->all())),
        ];
    }

    private function websiteText(ProspectReport $report): string
    {
        $text = trim((string) data_get($report->website_evidence, 'content_text', ''));

        if ($text !== '') {
            return $text;
        }

        return trim(collect((array) data_get($report->website_evidence, 'pages', []))
            ->map(fn (array $page): string => trim((string) ($page['title'] ?? '').' '.implode(' ', (array) ($page['headings'] ?? [])).' '.mb_substr((string) ($page['text'] ?? ''), 0, 1200)))
            ->implode(' '));
    }

    private function websitePresence(ProspectReport $report, string $offering): string
    {
        $text = mb_strtolower(trim($this->websiteText($report)));

        if ($text === '') {
            return 'unknown';
        }

        $tokens = $this->offeringTokens($offering);

        if ($tokens === []) {
            return 'unknown';
        }

        $matched = collect($tokens)->filter(fn (string $token): bool => str_contains($text, mb_strtolower($token)));

        return $matched->count() >= min(2, count($tokens)) ? 'present' : 'missing';
    }

    /**
     * @return array<int, string>
     */
    private function offeringTokens(string $offering): array
    {
        $words = preg_split('/\s+/', mb_strtolower(trim(Str::ascii($offering))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $word): bool => mb_strlen($word) >= 4));
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function keywordMentions(string $keyword, array $tokens): bool
    {
        $normalized = mb_strtolower(trim(Str::ascii($keyword)));

        return $tokens !== [] && collect($tokens)->every(fn (string $token): bool => str_contains($normalized, mb_strtolower($token)));
    }

    private function demandScore(int $maxLocalVolume): int
    {
        $cap = max(1, (int) config('services.prospect_intelligence.demand_score_cap', 3000));

        return (int) round(max(5, min(100, log1p(min($maxLocalVolume, $cap)) / log1p($cap) * 100)));
    }

    /**
     * @param  array<int, mixed>  $intents
     */
    private function intentScore(array $intents): int
    {
        if ($intents === []) {
            return 50;
        }

        $text = mb_strtolower(implode(' ', array_map('strval', $intents)));

        if (str_contains($text, 'commercial') || str_contains($text, 'transactional') || str_contains($text, 'local provider') || str_contains($text, 'emergency')) {
            return 90;
        }

        if (str_contains($text, 'navigational')) {
            return 65;
        }

        if (str_contains($text, 'informational')) {
            return 35;
        }

        return 50;
    }

    private function jobValue(ProspectReport $report, string $offering): int
    {
        $category = mb_strtolower(trim((string) $report->category));
        $offering = mb_strtolower($offering);
        $emergency = str_contains($offering, 'emergency') || str_contains($offering, '24 hour') || str_contains($offering, '24/7');
        $installation = str_contains($offering, 'install') || str_contains($offering, 'replacement');
        $trades = str_contains($category, 'plumb') || str_contains($category, 'hvac') || str_contains($category, 'heating') || str_contains($category, 'cooling');

        return match (true) {
            $emergency => 100,
            $installation && $trades => 85,
            $trades => 70,
            default => 50,
        };
    }

    private function offeringKey(string $offering): string
    {
        $value = mb_strtolower(trim(Str::ascii($offering)));
        $value = (string) preg_replace('/[^a-z0-9]+/', '-', $value);

        return trim($value, '-');
    }

    private function normalizeSubjectKey(string $subjectKey): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim(Str::ascii($subjectKey))));
    }

    /**
     * @param  array<string, mixed>  $cluster
     */
    private function visibilityWhy(string $offering, array $cluster, ?float $topThree, ?float $competitorShare): string
    {
        $volume = $cluster['max_local_volume'] ?? null;
        $base = $offering.' is confirmed on the profile but is not appearing in the top Google Maps results as often as a relevant competitor.';

        if ($volume !== null) {
            $base .= ' Customers in your area search for this about '.number_format($volume).' times a month.';
        }

        if ($topThree !== null && $competitorShare !== null) {
            $base .= ' The measured top competitor was in the top three in '.number_format($competitorShare, 1).'% of sampled points versus '.number_format($topThree, 1).'% for this business.';
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $cluster
     */
    private function unconfirmedSummary(string $name, array $cluster): string
    {
        $volume = $cluster['max_local_volume'] ?? null;
        $demand = $volume !== null
            ? ' People in your service area search for related terms about '.number_format($volume).' times a month.'
            : '';

        return 'Greplio found relevant local demand for '.$name.', but could not confirm from the profile or website whether you offer it.'.$demand;
    }

    /**
     * @param  array<string, mixed>  $cluster
     */
    private function unconfirmedWhy(string $name, array $cluster): string
    {
        $volume = $cluster['max_local_volume'] ?? null;

        return $volume !== null
            ? 'If you offer '.$name.', this demand is being missed; if you do not, Greplio will not recommend it again.'
            : 'Greplio only recommends services the business actually provides, so this needs your confirmation.';
    }

    private function offeringNameFromKeyword(string $keyword, ProspectReport $report): string
    {
        $mapping = collect((array) data_get($report->search_demand, 'service_keyword_intelligence.by_keyword', []));

        foreach ($mapping as $mappedKeyword => $row) {
            if (mb_strtolower(trim((string) $mappedKeyword)) === mb_strtolower(trim($keyword)) && filled($row['offering'] ?? null)) {
                return (string) $row['offering'];
            }
        }

        $city = app(QueryTaxonomy::class)->city((string) $report->address);
        $cityPattern = $city !== '' ? preg_quote($city, '/') : '';
        $residual = preg_replace('/\b('.$cityPattern.'|near|in|the|a|an|service|services|repair|installation)\b/iu', ' ', mb_strtolower($keyword)) ?? '';
        $words = preg_split('/\s+/', trim($residual), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(fn (string $word): string => ucfirst($word), $words));
    }

    /**
     * @param  array<string, mixed>  $opportunity
     */
    private function evidenceFreshness(array $opportunity, ProspectReport $report): string
    {
        $observedAt = $report->observed_at ?? $report->created_at;

        return $observedAt?->toIso8601String() ?? now()->toIso8601String();
    }

    /**
     * @param  Collection<int, GrowthOpportunityDecision>  $decisions
     */
    private function decisionFor(Collection $decisions, string $subjectType, string $subjectKey): ?GrowthOpportunityDecision
    {
        return $decisions
            ->first(fn (GrowthOpportunityDecision $decision): bool => $decision->subject_type === $subjectType
                && $this->normalizeSubjectKey($decision->subject_key) === $this->normalizeSubjectKey($subjectKey));
    }
}
