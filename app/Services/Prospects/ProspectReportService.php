<?php

namespace App\Services\Prospects;

use App\Jobs\BuildProspectReportJob;
use App\Jobs\GenerateGrowthReportJob;
use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\ProspectEvent;
use App\Models\ProspectProviderCall;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileOptimization\ProfileAnalysisContext;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProspectReportService
{
    private bool $internalValidation = false;

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly ConnectedIdentityMatcher $identityMatcher,
        private readonly ProfileAnalysisEngine $analysis,
        private readonly ProspectBudgetService $budgets,
        private readonly ProspectProviderCheckpointService $checkpoints,
        private readonly ProspectEvidenceValidator $evidence,
        private readonly ProspectSettingsService $settings,
        private readonly ComprehensiveProfileAuditService $comprehensiveAudit,
        private readonly SearchIntelligenceService $searchIntelligence,
        private readonly KeywordIntelligenceService $keywordIntelligence,
        private readonly GeographicRankingScanService $geographicScan,
        private readonly TrackingPortfolio $portfolio,
        private readonly ManagementPlanService $managementPlans,
        private readonly GrowthActionPlanner $actionPlanner,
        private readonly PromptRegistryService $prompts,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $aiBudgets,
        private readonly PreparedWorkService $preparedWork,
        private readonly PublicActivityService $publicActivity,
        private readonly ReviewThemeService $reviewThemes,
        private readonly ReviewReplyDraftService $replyDrafts,
        private readonly BusinessUnderstandingService $businessUnderstanding,
        private readonly RankingInterpretationService $rankingInterpretation,
        private readonly CompetitorIntelligenceService $competitorIntelligence,
    ) {}

    public function queue(
        ProspectSearch $search,
        string $listingKey,
        bool $dispatch = true,
        bool $reuseExisting = true,
        string $authorizationMode = 'public',
        ?array $preliminary = null,
    ): ProspectReport {
        $candidate = collect((array) $search->candidates)->firstWhere('key', $listingKey);

        if (! is_array($candidate)) {
            throw new ProspectIntelligenceException('listing_invalid', 'Select one of the listed public businesses.');
        }

        $existing = $search->reports()->where('listing_key', $listingKey)->first();

        if ($existing instanceof ProspectReport) {
            return $existing;
        }

        $reusable = $reuseExisting ? $this->reusableFor($candidate) : null;

        $versions = app(IntelligenceVersions::class);

        // Outdated AI wording is never served as current: it is analysed again
        // from the evidence already held.
        if ($reusable instanceof ProspectReport && $this->settings->aiEnabled() && $versions->outdatedStages($reusable) !== []) {
            $rebuild = $search->reports()->create([
                'uuid' => (string) Str::uuid(),
                'listing_key' => $listingKey,
                'anonymous_session_hash' => $search->anonymous_session_hash,
                'place_id' => $candidate['place_id'] ?? null,
                'cid' => $candidate['cid'] ?? null,
                'business_name' => (string) $candidate['name'],
                'address' => $candidate['address'] ?? null,
                'category' => $candidate['category'] ?? null,
                'status' => 'queued',
                'public_token_hash' => hash('sha256', Str::random(64)),
                // New wording does not make the evidence any younger.
                'expires_at' => $reusable->expires_at,
                'analysis_status' => 'pending',
                'cost_basis' => 'estimated',
                'source_metadata' => [
                    'authorization_mode' => $authorizationMode === 'internal_validation' ? $authorizationMode : 'public',
                    'rebuild_of_report_uuid' => $reusable->uuid,
                ],
            ]);

            if ($dispatch) {
                BuildProspectReportJob::dispatch($rebuild->getKey())->onQueue('ai');
            }

            return $rebuild;
        }

        if ($reusable instanceof ProspectReport) {
            // A scoring change is recalculated from stored evidence, with no AI.
            if ($versions->deterministicOutdated($reusable)) {
                $readiness = app(ProfileReadinessScore::class)->compute($reusable);
                $reusable->forceFill([
                    'readiness_score' => $readiness['score'],
                    'readiness_score_methodology' => $readiness['methodology_version'],
                ])->save();
            }

            if ($search->anonymous_session_hash === null
                || hash_equals((string) $reusable->anonymous_session_hash, (string) $search->anonymous_session_hash)) {
                if ($dispatch) {
                    GenerateGrowthReportJob::ensure($reusable);
                }

                return $reusable;
            }

            $copy = $reusable->replicate();
            $copy->forceFill([
                'uuid' => (string) Str::uuid(),
                'prospect_search_id' => $search->getKey(),
                'anonymous_session_hash' => $search->anonymous_session_hash,
                'public_token_hash' => hash('sha256', Str::random(64)),
                'public_token_encrypted' => null,
                'actual_provider_cost_usd' => 0,
                'cost_basis' => 'cached_permitted_reuse',
                'competitor_comparison' => $this->withRecordedDistances((array) $reusable->competitor_comparison, (array) $reusable->business_snapshot),
                'source_metadata' => [
                    ...(array) $reusable->source_metadata,
                    'cache_reused_from_report_uuid' => $reusable->uuid,
                ],
                'expires_at' => now()->addDays($this->settings->reportTtlDays()),
                'created_at' => now(),
                'updated_at' => now(),
            ])->save();

            ProspectEvent::query()->create([
                'prospect_search_id' => $search->getKey(),
                'prospect_report_id' => $copy->getKey(),
                'event' => 'report_cache_reused',
            ]);
            if ($dispatch) {
                GenerateGrowthReportJob::ensure($copy, $reusable);
            }

            return $copy;
        }

        $report = $search->reports()->create([
            'uuid' => (string) Str::uuid(),
            'listing_key' => $listingKey,
            'anonymous_session_hash' => $search->anonymous_session_hash,
            'place_id' => $candidate['place_id'] ?? null,
            'cid' => $candidate['cid'] ?? null,
            'business_name' => (string) $candidate['name'],
            'address' => $candidate['address'] ?? null,
            'category' => $candidate['category'] ?? null,
            'status' => 'queued',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(max(1, (int) app(ProspectSettingsService::class)->reportTtlDays())),
            'analysis_status' => 'pending',
            'cost_basis' => 'estimated',
            'source_metadata' => [
                'authorization_mode' => in_array($authorizationMode, ['public', 'internal_validation'], true)
                    ? $authorizationMode
                    : 'public',
                ...($preliminary === null ? [] : ['preliminary' => $preliminary]),
            ],
            'progress' => $this->initialPublicProgress(),
        ]);

        if ($dispatch) {
            BuildProspectReportJob::dispatch($report->getKey())->onQueue('ai');
        }

        return $report;
    }

    /**
     * The newest finished analysis of the same Google listing, when one may still be used.
     *
     * @param  array<string, mixed>  $candidate
     */
    public function reusableFor(array $candidate): ?ProspectReport
    {
        $id = ProspectReport::query()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->where('analysis_status', 'completed_with_ai')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->when(
                filled($candidate['place_id'] ?? null),
                fn ($query) => $query->where('place_id', $candidate['place_id']),
                fn ($query) => $query->where('cid', $candidate['cid'] ?? '__missing_cid__'),
            )
            ->latest('observed_at')
            ->latest('id')
            // Sort ids only: full report rows overflow the sort buffer.
            ->value('id');

        return $id === null ? null : ProspectReport::query()->find($id);
    }

    public function build(ProspectReport $report): ProspectReport
    {
        $lock = Cache::lock('prospect-report:'.$report->getKey(), 300);

        if (! $lock->get()) {
            throw new ProspectIntelligenceException('analysis_in_progress', 'This public report is already being generated.');
        }

        try {
            $report->refresh();

            if (in_array($report->status, ['completed', 'completed_partial', 'failed', 'revoked'], true)) {
                return $report;
            }

            $rebuildOf = data_get($report->source_metadata, 'rebuild_of_report_uuid');
            $previous = $rebuildOf === null ? null : ProspectReport::query()->where('uuid', $rebuildOf)->first();

            if ($previous instanceof ProspectReport && filled($previous->business_snapshot)) {
                return $this->rebuild($report, $previous);
            }

            $report->forceFill(['status' => 'running', 'analysis_status' => 'running'])->save();
            $candidate = collect((array) $report->search->candidates)
                ->firstWhere('key', $report->listing_key);

            if (! is_array($candidate)) {
                throw new ProspectIntelligenceException('listing_invalid', 'The selected public listing is no longer available.');
            }

            $providerCost = (float) data_get($report->search->source_metadata, 'cost_usd', 0);
            $preliminary = (array) data_get($report->source_metadata, 'preliminary', []);
            $focusLocality = trim((string) data_get($preliminary, 'context.locality', ''));
            $this->setPublicProgress($report, 'acquiring_business_profile', complete: ['queued']);
            $business = $this->businessDetail(
                $report->search,
                $report,
                'report-detail:'.$report->uuid,
                $candidate,
                $providerCost,
                $this->internalValidation,
            );
            $this->setPublicProgress($report, 'collecting_public_activity', complete: ['acquiring_business_profile']);
            $locationName = $focusLocality !== '' ? $focusLocality : $this->locationName($business, $report);
            $context = $this->marketContext($business, $locationName);
            $business = $this->addPublicActivity(
                $business,
                'report-activity:'.$report->uuid,
                $providerCost,
                $this->internalValidation,
                $locationName,
                (string) $context['language'],
            );
            $this->setPublicProgress($report, 'researching_search_focus', complete: ['collecting_public_activity']);
            $business = $this->analyzeReviews($business);
            $comprehensive = $this->comprehensiveAudit->public($business);
            $reusedPreliminary = filled(data_get($preliminary, 'search_demand'))
                || filled(data_get($preliminary, 'queries'));
            $discovery = $reusedPreliminary
                ? ['queries' => (array) data_get($preliminary, 'queries', []), 'intelligence' => (array) data_get($preliminary, 'intelligence', [])]
                : $this->searchIntelligence->discoverQueries(
                    $business,
                    $locationName,
                    $context['country'],
                    $context['language'],
                );
            $queries = $discovery['queries'];
            $sightings = [];

            $this->setPublicProgress($report, 'measuring_local_visibility', complete: ['researching_search_focus']);
            foreach ($queries as $query) {
                $sightings[] = $this->mapsSearch(
                    $report->search,
                    $report,
                    'report-maps:'.$report->uuid,
                    $business,
                    $query,
                    $locationName,
                    $providerCost,
                    $this->internalValidation,
                );
            }

            $competitors = $this->competitors($business, $sightings);
            $visibility = $this->visibility($queries, $sightings, $business, $context['language']);
            $preliminaryDemand = (array) data_get($preliminary, 'search_demand', []);
            if ($this->enabledSearchDemand() && filled($preliminaryDemand)) {
                $searchDemand = $this->applySelectedSearchFocus($preliminaryDemand, (array) data_get($preliminary, 'keywords', []));
                $providerCost += (float) data_get($preliminaryDemand, 'research.provider_cost_usd', 0);
            } else {
                $searchDemand = $this->enabledSearchDemand()
                    ? $this->searchDemandResearch(
                        $business,
                        $locationName,
                        $context['country'],
                        $context['language'],
                        'report-demand:'.$report->uuid,
                        $this->internalValidation,
                        $discovery['intelligence']['candidates'] ?? [],
                        $comprehensive,
                    )
                    : $this->unavailableSearchDemand('Keyword demand research is not enabled for public reports.');
            }
            $this->setPublicProgress($report, 'comparing_competitors', complete: ['measuring_local_visibility']);
            $geoRadiusMeters = is_numeric(data_get($preliminary, 'geo_area.radius_meters'))
                ? (int) data_get($preliminary, 'geo_area.radius_meters')
                : null;
            $visibility = $this->addGeographicVisibility(
                $business,
                $visibility,
                $this->geoScanQueries($searchDemand, (array) ($discovery['intelligence'] ?? []), $queries),
                $context['language'],
                'geo-scan:'.$report->uuid,
                $this->internalValidation,
                $providerCost,
                $context['country'],
                $geoRadiusMeters,
            );
            $visibility['ranking_interpretation'] = $this->rankingInterpretation->interpret($business, $visibility, $searchDemand);
            $searchDemand = $this->portfolio->freeze($searchDemand, $visibility);
            $deterministic = $this->opportunities($business, $competitors, $comprehensive);
            $comparison = $this->comparison($business, $competitors);
            $this->setPublicProgress($report, 'generating_ai_insights', complete: ['comparing_competitors']);
            $competitorIntelligence = $this->competitorIntelligence->analyze(
                $report,
                $business,
                $comparison,
                $visibility,
                $searchDemand,
                (array) ($comprehensive['service_inventory'] ?? []),
                (string) $context['language'],
                $locationName,
                'competitor-intelligence:'.$report->uuid,
                $this->internalValidation,
                $providerCost,
            );
            $comparisonForPrioritization = [...$comparison, 'competitor_intelligence' => $competitorIntelligence];
            $analysis = $this->prioritize($report, $business, $comparisonForPrioritization, $visibility, $deterministic, $comprehensive, (string) $context['language']);
            $businessUnderstanding = $this->businessUnderstanding($report, $business, $comprehensive, $this->understandingEnrichment($business, $comparison, $visibility, $searchDemand));
            $summary = $this->summary($business, $competitors, $analysis['summary']);
            $this->setPublicProgress($report, 'preparing_improvements', complete: ['generating_ai_insights']);
            $preparedWork = $this->preparedWork->buildPublic($business, $comprehensive, [
                'country' => $context['country'],
                'language' => $context['language'],
                'keywords' => collect((array) ($searchDemand['acquisition_keywords'] ?? []))->pluck('keyword')->filter()->values()->all(),
                'understanding' => (array) data_get($businessUnderstanding, 'dimensions', []),
            ]);
            $managementPlan = $this->actionPlanner->plan($business, $preparedWork, app(LocalVisibilityService::class)->currentMeasurement($visibility));
            $this->setPublicProgress($report, 'constructing_report', complete: ['preparing_improvements']);
            $hasProviderFailure = collect(data_get($visibility, 'queries', []))
                ->contains(fn (array $query): bool => ($query['status'] ?? null) === 'provider_failure');
            $providerCheckpoints = $report->providerCalls()->get();
            [$coverageSummary, $sectionAnalysis] = $this->markQualityEvaluated(
                (array) $comprehensive['coverage_summary'],
                (array) $comprehensive['section_analysis'],
                (array) $analysis['opportunities'],
            );

            $report->forceFill([
                'status' => $hasProviderFailure ? 'completed_partial' : 'completed',
                'business_snapshot' => $business,
                'registry_version' => $comprehensive['registry_version'],
                'coverage_summary' => $coverageSummary,
                'service_inventory' => $comprehensive['service_inventory'] ?? null,
                'profile_field_matrix' => $comprehensive['profile_field_matrix'] ?? null,
                'section_analysis' => $sectionAnalysis,
                'evidence_graph' => $comprehensive['evidence_graph'],
                'website_evidence' => $comprehensive['website_evidence'],
                'competitor_comparison' => $comparison,
                'competitor_intelligence' => $competitorIntelligence,
                'search_visibility' => $visibility,
                'local_visibility' => app(LocalVisibilityService::class)->compute($visibility),
                'search_demand' => $searchDemand,
                'search_intelligence' => $discovery['intelligence'],
                'management_plan' => $managementPlan,
                'prepared_work' => $preparedWork,
                'strengths' => $analysis['strengths'],
                'opportunities' => $analysis['opportunities'],
                'summary' => $summary,
                'limitations' => $analysis['limitations'],
                'source_metadata' => [
                    'provider' => 'dataforseo',
                    'observed_at' => now()->toIso8601String(),
                    'queries' => $queries,
                    'competitor_count' => count($competitors),
                    'identity_verification' => $business['identity_verification'] ?? null,
                    'provider_checkpoints' => $providerCheckpoints->countBy('status')->all(),
                    'provider_failures' => $providerCheckpoints->whereIn('status', ['failed', 'ambiguous'])->count(),
                    'effective_prompt' => $analysis['effective_prompt'] ?? null,
                    'comprehensive_audit' => [
                        'registry_version' => $comprehensive['registry_version'],
                        'coverage_summary' => $comprehensive['coverage_summary'],
                        'limitations' => $comprehensive['limitations'],
                    ],
                ],
                'observed_at' => now(),
                'analysis_status' => $analysis['mode'],
                'business_understanding' => $businessUnderstanding,
                'ai_brain_prompt_id' => $analysis['prompt_id'],
                'prompt_version' => $analysis['prompt_version'],
                'ai_knowledge_version_id' => $analysis['knowledge_id'],
                'knowledge_version' => $analysis['knowledge_version'],
                'ai_execution_id' => $analysis['execution_id'],
                'input_tokens' => $analysis['input_tokens'],
                'output_tokens' => $analysis['output_tokens'],
                'estimated_ai_cost_usd' => $analysis['ai_cost'],
                'retention_expires_at' => now()->addDays(
                    app(ProspectSettingsService::class)->retentionDays(),
                ),
                'actual_provider_cost_usd' => round($providerCost, 6),
                'cost_basis' => $providerCost > 0 ? 'provider_reported_or_worst_case' : 'not_charged',
                'error_code' => null,
                'error_message' => null,
            ])->save();
            ProspectEvent::query()->create([
                'prospect_search_id' => $report->prospect_search_id,
                'prospect_report_id' => $report->getKey(),
                'event' => 'report_completed',
                'metadata' => [
                    'analysis_status' => $analysis['mode'],
                    'competitor_count' => count($competitors),
                    'provider_cost_usd' => round($providerCost, 6),
                ],
            ]);
            $readiness = app(ProfileReadinessScore::class)->compute($report);
            $report->forceFill([
                'readiness_score' => $readiness['score'],
                'readiness_score_methodology' => $readiness['methodology_version'],
                'source_metadata' => [...(array) $report->source_metadata, IntelligenceVersions::METADATA_KEY => $this->stageRecords(
                    $business, $comparison, $visibility, $deterministic, $comprehensive, $context['country'], $context['language'], $searchDemand, $businessUnderstanding, $preparedWork,
                )],
            ])->save();
            $this->addGrowthIntelligence($report->refresh());
            $this->refreshGrowthOpportunities($report->refresh());
            $this->setPublicProgress($report->refresh(), null, complete: array_keys($this->publicStages()));

            return $report->refresh();
        } catch (Throwable $exception) {
            $category = $exception instanceof ProspectIntelligenceException
                ? $exception->category
                : ($exception instanceof ProfileOptimizationException ? $exception->category : 'analysis_failed');
            $report->forceFill([
                'status' => 'failed',
                'analysis_status' => 'failed',
                'error_code' => $category,
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            ])->save();
            Log::warning('Public prospect report failed.', [
                'report_uuid' => $report->uuid,
                'category' => $category,
            ]);

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * Re-run only the deterministic and AI stages for a stored report using its
     * retained provider evidence. No provider call is made. The source report is
     * never modified; the result is a new revision. A stage whose version and
     * inputs are unchanged keeps its stored output without an AI call.
     */
    public function replayIntelligence(ProspectReport $source, ?ProspectReport $into = null, bool $internalValidation = true): ProspectReport
    {
        $previousMode = $this->internalValidation;
        $this->internalValidation = $internalValidation;

        try {
            $report = $source->replicate([
                'uuid', 'public_token_hash', 'public_token_encrypted', 'analysis_status', 'status',
                'readiness_score', 'readiness_score_methodology', 'ai_execution_id',
            ]);
            $metadata = Arr::except((array) $source->source_metadata, [ReportSnapshot::METADATA_KEY, IntelligenceVersions::METADATA_KEY, 'intelligence_outdated', 'rebuild_of_report_uuid', 'cache_reused_from_report_uuid']);

            if ($into === null) {
                $report->uuid = (string) Str::uuid();
                $report->public_token_hash = hash('sha256', Str::random(64));
                $report->listing_key = hash('sha256', $source->listing_key.'|replay|'.$report->uuid);
            } else {
                $report = $into->forceFill(Arr::except($report->getAttributes(), ['uuid', 'prospect_search_id', 'listing_key', 'anonymous_session_hash', 'public_token_hash', 'public_token_encrypted', 'expires_at', 'created_at', 'updated_at']));
                $metadata['authorization_mode'] = data_get($into->getOriginal('source_metadata'), 'authorization_mode', $metadata['authorization_mode'] ?? 'public');
            }

            $report->status = 'running';
            $report->analysis_status = 'running';
            $report->source_metadata = $metadata;
            $report->save();

            $versions = app(IntelligenceVersions::class);
            $business = (array) $source->business_snapshot;
            $business = $this->analyzeReviews($business);
            $report->business_snapshot = $business;
            $locationName = $this->locationName($business, $source);

            $visibility = (array) $source->search_visibility;
            $demand = (array) $source->search_demand;
            $classificationFailed = false;
            $language = (string) ($demand['language'] ?? data_get($source->source_metadata, 'language', 'en'));
            $country = (string) ($demand['country'] ?? 'United States');

            if (data_get($source->source_metadata, IntelligenceVersions::METADATA_KEY.'.keyword_classification.version') !== $versions->version('keyword_classification')) {
                $reclassified = $this->keywordIntelligence->reclassify($demand, $business, $locationName, $country, $language);
                $classificationFailed = $reclassified === $demand;
                $demand = $reclassified;
            }

            $searchDemand = $this->portfolio->freeze(app(QueryTaxonomy::class)->reassess($demand, $business, $locationName), $visibility);
            $competitors = array_map(fn ($competitor): array => [...(array) $competitor, 'best_position' => $competitor['sampled_best_position'] ?? null], (array) data_get($source->competitor_comparison, 'competitors', []));
            $comprehensive = $this->comprehensiveAudit->public($business);
            $deterministic = $this->opportunities($business, $competitors, $comprehensive);
            $comparison = $this->comparison($business, $competitors);
            $providerCost = 0.0;
            $competitorIntelligence = $this->competitorIntelligence->analyze(
                $report,
                $business,
                $comparison,
                $visibility,
                $searchDemand,
                (array) ($comprehensive['service_inventory'] ?? []),
                $language,
                $locationName,
                'competitor-intelligence-replay:'.$report->uuid,
                $internalValidation,
                $providerCost,
                enrich: false,
                priorIntelligence: (array) $source->competitor_intelligence,
            );
            $comparisonForPrioritization = [...$comparison, 'competitor_intelligence' => $competitorIntelligence];

            $reused = [];
            $analysis = null;

            if ($source->analysis_status === 'completed_with_ai' && $versions->reusable($source, 'prioritization', $this->prioritizationInput($business, $comparison, $visibility, $deterministic, $language))) {
                $reused[] = 'prioritization';
                $analysis = [
                    'mode' => $source->analysis_status, 'strengths' => $source->strengths, 'opportunities' => $source->opportunities,
                    'limitations' => $source->limitations, 'summary' => null, 'prompt_id' => $source->ai_brain_prompt_id,
                    'prompt_version' => $source->prompt_version, 'execution_id' => $source->ai_execution_id,
                    'input_tokens' => null, 'output_tokens' => null, 'ai_cost' => 0,
                ];
            }

            $analysis ??= $this->prioritize($report, $business, $comparisonForPrioritization, $visibility, $deterministic, $comprehensive, $language);

            if ($versions->reusable($source, 'business_understanding', $this->understandingInput($business, $comprehensive, $this->understandingEnrichment($business, $comparison, $visibility, $searchDemand)))) {
                $reused[] = 'business_understanding';
                $businessUnderstanding = $source->business_understanding;
            } else {
                $businessUnderstanding = $this->businessUnderstanding(
                    $report,
                    $business,
                    $comprehensive,
                    $this->understandingEnrichment($business, $comparison, $visibility, $searchDemand),
                );
            }

            $keywords = collect((array) ($searchDemand['acquisition_keywords'] ?? []))->pluck('keyword')->filter()->values()->all();

            if ($versions->reusable($source, 'prepared_work', $this->preparedInput($business, $country, $language))) {
                $reused[] = 'prepared_work';
                $preparedWork = (array) $source->prepared_work;
            } else {
                $preparedWork = $this->preparedWork->buildPublic($business, $comprehensive, [
                    'country' => $country,
                    'language' => $language,
                    'keywords' => $keywords,
                    'understanding' => (array) data_get($businessUnderstanding, 'dimensions', []),
                ]);
            }

            $measurement = app(LocalVisibilityService::class)->currentMeasurement($visibility);

            if ($versions->reusable($source, 'growth_plan', $this->planInput($business, $preparedWork, $measurement))) {
                $reused[] = 'growth_plan';
                $managementPlan = (array) $source->management_plan;
            } else {
                $managementPlan = $this->actionPlanner->plan($business, $preparedWork, $measurement);
            }

            [$coverageSummary, $sectionAnalysis] = $this->markQualityEvaluated((array) $comprehensive['coverage_summary'], (array) $comprehensive['section_analysis'], (array) $analysis['opportunities']);
            $visibility['ranking_interpretation'] = $this->rankingInterpretation->interpret($business, $visibility, $searchDemand);

            $report->forceFill([
                'status' => $source->status,
                'business_snapshot' => $business,
                'search_demand' => $searchDemand,
                'search_visibility' => $visibility,
                'registry_version' => $comprehensive['registry_version'],
                'coverage_summary' => $coverageSummary,
                'service_inventory' => $comprehensive['service_inventory'] ?? null,
                'profile_field_matrix' => $comprehensive['profile_field_matrix'] ?? null,
                'section_analysis' => $sectionAnalysis,
                'evidence_graph' => $comprehensive['evidence_graph'],
                'competitor_comparison' => $this->withRecordedDistances($comparison, $business),
                'competitor_intelligence' => $competitorIntelligence,
                'local_visibility' => app(LocalVisibilityService::class)->compute($visibility),
                'management_plan' => $managementPlan,
                'prepared_work' => $preparedWork,
                'strengths' => $analysis['strengths'],
                'opportunities' => $analysis['opportunities'],
                'summary' => $analysis['summary'] === null ? $source->summary : $this->summary($business, $competitors, $analysis['summary']),
                'limitations' => $analysis['limitations'],
                'analysis_status' => $analysis['mode'],
                'business_understanding' => $businessUnderstanding,
                'ai_brain_prompt_id' => $analysis['prompt_id'],
                'prompt_version' => $analysis['prompt_version'],
                'ai_execution_id' => $analysis['execution_id'],
                'input_tokens' => $analysis['input_tokens'],
                'output_tokens' => $analysis['output_tokens'],
                'estimated_ai_cost_usd' => $analysis['ai_cost'],
                'actual_provider_cost_usd' => 0,
                'cost_basis' => 'replay_of_retained_evidence',
                'source_metadata' => [...$metadata,
                    'replay_of_report_uuid' => $source->uuid,
                    'effective_prompt' => $analysis['effective_prompt'] ?? data_get($source->source_metadata, 'effective_prompt'),
                    'reused_ai_stages' => $reused,
                    IntelligenceVersions::METADATA_KEY => array_filter([
                        ...$this->stageRecords($business, $comparison, $visibility, $deterministic, $comprehensive, $country, $language, $searchDemand, $businessUnderstanding, $preparedWork),
                        // Wording that could not be classified again keeps its old record.
                        ...($classificationFailed ? ['keyword_classification' => data_get($source->source_metadata, IntelligenceVersions::METADATA_KEY.'.keyword_classification')] : []),
                    ]),
                ],
                // A replay analyses retained evidence; it observes nothing new.
                'observed_at' => $source->observed_at,
                'error_code' => null,
                'error_message' => null,
            ])->save();
            $readiness = app(ProfileReadinessScore::class)->compute($report);
            $report->forceFill(['readiness_score' => $readiness['score'], 'readiness_score_methodology' => $readiness['methodology_version']])->save();

            if (in_array('growth_intelligence', $this->addGrowthIntelligence($report->refresh(), $source), true)) {
                $report->source_metadata = [...(array) $report->source_metadata, 'reused_ai_stages' => [...$reused, 'growth_intelligence']];
                $report->save();
            }

            return $report->refresh();
        } finally {
            $this->internalValidation = $previousMode;
        }
    }

    /**
     * A new revision of a stored report in which only Business Growth
     * Intelligence is produced again. No provider call is made and no other
     * stage runs; the source report is not written.
     */
    public function refreshGrowthIntelligence(ProspectReport $source, bool $internalValidation = true): ProspectReport
    {
        $previousMode = $this->internalValidation;
        $this->internalValidation = $internalValidation;

        try {
            $copy = $this->copyForNewRevision($source);
            $this->addGrowthIntelligence($copy);
            $this->refreshGrowthOpportunities($copy);

            return $copy->refresh();
        } finally {
            $this->internalValidation = $previousMode;
        }
    }

    /**
     * Stores the judgement beside the business understanding it extends, with
     * the record of what produced it.
     *
     * @return array<int, string> stages reused from the source revision
     */
    private function addGrowthIntelligence(ProspectReport $report, ?ProspectReport $source = null): array
    {
        $growth = app(GrowthIntelligence::class);
        $versions = app(IntelligenceVersions::class);
        $input = $growth->input($report);
        $stored = data_get($source?->business_understanding, 'growth');
        $reused = data_get($stored, 'mode') === 'ai' && $versions->reusable($source, 'growth_intelligence', $input);
        $report->business_understanding = [
            ...(array) $report->business_understanding,
            'growth' => $reused ? $stored : $growth->analyze($report, $this->internalValidation),
        ];
        $metadata = (array) $report->source_metadata;
        data_set($metadata, IntelligenceVersions::METADATA_KEY.'.growth_intelligence', $versions->record('growth_intelligence', $input));
        $report->source_metadata = $metadata;
        $report->save();

        return $reused ? ['growth_intelligence'] : [];
    }

    /**
     * Compose and persist the deterministic growth opportunities for one report
     * from its retained evidence. No provider or AI call is made.
     */
    public function refreshGrowthOpportunities(
        ProspectReport $report,
        ?int $tenantId = null,
        ?int $locationId = null,
        ?string $teamId = null,
    ): ProspectReport {
        $output = app(GrowthOpportunityEngine::class)->generate($report, $tenantId, $locationId, $teamId);
        $report->forceFill(['growth_opportunities' => $output])->save();

        return $report->refresh();
    }

    /**
     * The same stored evidence and analysis in a new report row, so that the
     * current presentation rules apply while the source revision stays as it
     * was. Nothing is analysed or observed again, and the source's expiry is
     * kept.
     */
    public function copyForNewRevision(ProspectReport $source): ProspectReport
    {
        $copy = $source->replicate(['uuid', 'public_token_hash', 'public_token_encrypted']);
        $copy->uuid = (string) Str::uuid();
        $copy->public_token_hash = hash('sha256', Str::random(64));
        $copy->listing_key = hash('sha256', $source->listing_key.'|revision|'.$copy->uuid);
        $copy->source_metadata = [
            ...Arr::except((array) $source->source_metadata, [ReportSnapshot::METADATA_KEY]),
            'replay_of_report_uuid' => $source->uuid,
        ];
        $copy->actual_provider_cost_usd = 0;
        $copy->estimated_ai_cost_usd = 0;
        $copy->cost_basis = 'replay_of_retained_evidence';
        $copy->save();

        return $copy->refresh();
    }

    /**
     * Brings an outdated reusable report up to date for a new search. If the
     * new analysis cannot be completed (for example the budget is exhausted),
     * the previous validated report is shown, labelled as the earlier version.
     */
    private function rebuild(ProspectReport $report, ProspectReport $previous): ProspectReport
    {
        return Cache::lock('prospect-rebuild:'.$previous->uuid, 1500)->block(5, function () use ($report, $previous): ProspectReport {
            try {
                $rebuilt = $this->replayIntelligence($previous, $report, $this->internalValidation);
            } catch (Throwable $exception) {
                Log::warning('Report re-analysis failed; keeping the previous validated version.', ['report_uuid' => $report->uuid, 'error' => mb_substr($exception->getMessage(), 0, 200)]);
                $rebuilt = null;
            }

            if ($rebuilt?->analysis_status !== 'completed_with_ai') {
                $copy = Arr::except($previous->replicate()->getAttributes(), ['uuid', 'prospect_search_id', 'listing_key', 'anonymous_session_hash', 'public_token_hash', 'public_token_encrypted', 'expires_at', 'created_at', 'updated_at']);
                $report->refresh()->setRawAttributes([...$report->getAttributes(), ...$copy]);
                $report->source_metadata = [...(array) $previous->source_metadata, 'cache_reused_from_report_uuid' => $previous->uuid, 'intelligence_outdated' => true];
                $report->actual_provider_cost_usd = 0;
                $report->cost_basis = 'cached_permitted_reuse';
                $report->save();
                $rebuilt = $report->refresh();
            }

            ProspectEvent::query()->create([
                'prospect_search_id' => $rebuilt->prospect_search_id,
                'prospect_report_id' => $rebuilt->getKey(),
                'event' => 'report_completed',
                'metadata' => ['analysis_status' => $rebuilt->analysis_status, 'provider_cost_usd' => 0, 'rebuilt_from' => $previous->uuid],
            ]);

            return $rebuilt;
        });
    }

    /**
     * @return array<string, array{version: string, input: string}>
     */
    private function stageRecords(array $business, array $comparison, array $visibility, array $deterministic, array $comprehensive, string $country, string $language, array $searchDemand, ?array $understanding, array $preparedWork): array
    {
        $versions = app(IntelligenceVersions::class);
        $measurement = app(LocalVisibilityService::class)->currentMeasurement($visibility);

        return [
            'keyword_classification' => $versions->record('keyword_classification', [$country, $language, $business['category'] ?? null]),
            'business_understanding' => $versions->record('business_understanding', $this->understandingInput($business, $comprehensive, $this->understandingEnrichment($business, $comparison, $visibility, $searchDemand))),
            'prioritization' => $versions->record('prioritization', $this->prioritizationInput($business, $comparison, $visibility, $deterministic, $language)),
            'competitor_intelligence' => $versions->record('competitor_intelligence', $this->competitorInput($business, $comparison, $visibility, $searchDemand, (array) ($comprehensive['service_inventory'] ?? []))),
            // Text kept from an earlier method keeps that method's record.
            'review_themes' => (array) data_get($business, 'reviews_activity.themes.record') ?: $versions->record('review_themes', data_get($business, 'reviews_activity.sample', [])),
            'review_replies' => (array) data_get($business, 'reviews_activity.reply_drafts.record') ?: $versions->record('review_replies', data_get($business, 'reviews_activity.sample', [])),
            'prepared_work' => $versions->record('prepared_work', $this->preparedInput($business, $country, $language)),
            'growth_plan' => $versions->record('growth_plan', $this->planInput($business, $preparedWork, $measurement)),
        ];
    }

    private function understandingInput(array $business, array $comprehensive, array $enrichment = []): array
    {
        $promptAudit = $this->comprehensiveAudit->promptPayload($comprehensive);

        return $this->businessUnderstanding->input(
            $this->compactPublicObservation($business),
            $promptAudit['website_evidence'] ?? [],
            $enrichment,
        );
    }

    private function understandingEnrichment(array $business, ?array $comparison, ?array $visibility, ?array $searchDemand): array
    {
        return $this->businessUnderstanding->enrichment($business, $comparison, $visibility, $searchDemand);
    }

    private function prioritizationInput(array $business, array $comparison, array $visibility, array $deterministic, string $language): array
    {
        // Distance is for display, so filling it in later never re-runs the analysis.
        if (isset($comparison['competitors'])) {
            $comparison['competitors'] = array_map(fn ($competitor): array => Arr::except((array) $competitor, ['distance_meters']), (array) $comparison['competitors']);
        }

        return [Arr::except($this->compactPublicObservation($business), ['observed_at']), $comparison, app(LocalVisibilityService::class)->currentMeasurement($visibility)['measured'] ?? [], $deterministic, $language];
    }

    private function competitorInput(array $business, array $comparison, array $visibility, array $searchDemand, array $serviceInventory = []): array
    {
        return $this->competitorIntelligence->input($business, $comparison, $visibility, $searchDemand, $serviceInventory);
    }

    private function preparedInput(array $business, string $country, string $language): array
    {
        return [Arr::only($business, ['business_name', 'category', 'address', 'phone', 'website', 'services', 'description']), $country, $language];
    }

    private function planInput(array $business, array $preparedWork, array $measurement): array
    {
        return [
            array_map(fn (array $action): array => Arr::only($action, ['ref', 'detail', 'depends_on']), $this->actionPlanner->inventory($business, $preparedWork, $measurement)),
            $this->actionPlanner->facts($business, $measurement),
        ];
    }

    /**
     * Refresh only selected public evidence on a retained report: keyword
     * research, one geographic scan of the selected term and the review texts.
     * Everything else keeps its original observation. The source is untouched;
     * the result is a new report row built by the normal replay stages.
     * A prior refresh may be passed to reuse its paid scan and finished review
     * task, so a corrected rerun does not buy them again.
     */
    public function refreshSelectedEvidence(ProspectReport $source, ?ProspectReport $reuse = null, bool $keepReviews = false, ?string $keyword = null): ProspectReport
    {
        $started = microtime(true);
        $business = (array) $source->business_snapshot;
        $demand = (array) $source->search_demand;
        $visibility = (array) $source->search_visibility;
        $locationName = $this->locationName($business, $source);
        $context = $this->marketContext($business, $locationName);
        // The report's own market wins over re-guessing it from the address.
        $context['country'] = (string) ($demand['country'] ?? $context['country']);
        $context['language'] = (string) ($demand['language'] ?? $context['language']);
        $reference = 'evidence-refresh:'.$source->uuid.':'.now()->timestamp;
        $durations = [];
        $cost = ['keywords' => 0.0, 'geo_scan' => 0.0, 'reviews' => 0.0];

        if (! $keepReviews) {
            $mark = microtime(true);
            $reviews = $this->fetchReviews(
                $locationName,
                filled($business['place_id'] ?? null) ? (string) $business['place_id'] : null,
                filled($business['cid'] ?? null) ? (string) $business['cid'] : null,
                (string) $context['language'],
                $reference.':reviews',
                $cost['reviews'],
                true,
                data_get($reuse?->business_snapshot, 'reviews_activity.retrieval.task_id'),
            );
            $durations['reviews'] = round(microtime(true) - $mark, 1);

            if (! ($reviews['observed'] ?? false)) {
                throw new ProspectIntelligenceException('review_retrieval_empty', 'No review rows were returned: '.implode(' ', (array) ($reviews['limitations'] ?? [])).' Task: '.data_get($reviews, 'retrieval.task_id', 'none'));
            }

            $business['reviews_activity'] = $reviews;
        }

        $business = $this->analyzeReviews($business);

        $mark = microtime(true);
        $research = $this->searchDemandResearch(
            $business,
            $locationName,
            $context['country'],
            $context['language'],
            $reference.':demand',
            true,
            (array) data_get($source->search_intelligence, 'candidates', []),
        );
        $durations['keywords'] = round(microtime(true) - $mark, 1);
        $cost['keywords'] = (float) data_get($research, 'research.provider_cost_usd', 0);

        if (($research['geo_tracking_candidates'] ?? []) === []) {
            throw new ProspectIntelligenceException('keyword_selection_empty', 'The fresh research selected no tracking keyword: '.implode(' ', (array) ($research['limitations'] ?? [])));
        }

        // Exactly one scan: the single top-priority term, or a named term the
        // fresh research accepted.
        if ($keyword !== null && ! collect((array) ($research['acquisition_keywords'] ?? []))->contains('keyword', $keyword)) {
            throw new ProspectIntelligenceException('keyword_not_accepted', 'The fresh research did not accept "'.$keyword.'".');
        }

        $keyword ??= (string) $research['geo_tracking_candidates'][0]['keyword'];
        $mark = microtime(true);
        $paidScan = data_get($reuse?->search_visibility, 'geographic.0');

        // A scan bought for another market is kept as history, never as this market's measurement.
        if ($paidScan !== null && ($paidScan['language_code'] ?? null) !== $context['language']) {
            throw new ProspectIntelligenceException('scan_market_mismatch', 'The earlier paid scan used the "'.($paidScan['language_code'] ?? 'unknown').'" interface language, but this market is "'.$context['language'].'". Run the refresh without it.');
        }

        // A paid scan is kept only while the research still accepts its term.
        if ($paidScan !== null && ! collect((array) ($research['acquisition_keywords'] ?? []))->contains('keyword', $paidScan['keyword'] ?? null)) {
            throw new ProspectIntelligenceException('keyword_changed', "The paid scan term is no longer accepted; the selected term is now \"{$keyword}\".");
        }

        $scanned = $paidScan !== null
            ? ['geographic' => [$paidScan]]
            : $this->addGeographicVisibility($business, [], [$keyword], (string) $context['language'], $reference.':geo', true, $cost['geo_scan'], (string) $context['country']);
        $durations['geo_scan'] = round(microtime(true) - $mark, 1);
        $scanned['ranking_interpretation'] = $this->rankingInterpretation->interpret($business, $scanned, $research);

        $visibility['historical_geographic'] = (array) ($visibility['geographic'] ?? []);
        $visibility['geographic'] = (array) ($scanned['geographic'] ?? []);

        // Unsaved overlay; the stored source row is never written.
        $refreshed = clone $source;
        $refreshed->forceFill(['business_snapshot' => $business, 'search_demand' => $research, 'search_visibility' => $visibility,
            // Fresh research is already classified with the current rules.
            'source_metadata' => [...(array) $source->source_metadata, IntelligenceVersions::METADATA_KEY => [
                ...(array) data_get($source->source_metadata, IntelligenceVersions::METADATA_KEY, []),
                'keyword_classification' => app(IntelligenceVersions::class)->record('keyword_classification', [$context['country'], $context['language'], $business['category'] ?? null]),
            ]],
        ]);
        $report = $this->replayIntelligence($refreshed);
        $report->forceFill([
            'actual_provider_cost_usd' => round(array_sum($cost), 6),
            'cost_basis' => 'selected_evidence_refresh',
            'source_metadata' => [...(array) $report->source_metadata, 'evidence_refresh' => [
                'refreshed' => ['keyword_research', 'geographic_scan', ...($keepReviews ? [] : ['review_texts'])],
                'retained_from' => $source->observed_at?->toIso8601String(),
                'provider_cost_usd' => $cost,
                'earlier_attempt' => $reuse === null ? null : [
                    'report_uuid' => $reuse->uuid,
                    'provider_cost_usd' => data_get($reuse->source_metadata, 'evidence_refresh.provider_cost_usd'),
                    'duration_seconds' => data_get($reuse->source_metadata, 'evidence_refresh.duration_seconds'),
                ],
                'duration_seconds' => [...$durations, 'total' => round(microtime(true) - $started, 1)],
            ]],
        ])->save();

        return $report->refresh();
    }

    /**
     * Themes and reply drafts from retrieved review text, produced once and
     * then reused by every later rebuild.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function analyzeReviews(array $business): array
    {
        $sample = (array) data_get($business, 'reviews_activity.sample', []);

        if (! collect($sample)->contains(fn (mixed $row): bool => filled(data_get($row, 'text')))) {
            return $business;
        }

        $versions = app(IntelligenceVersions::class);

        foreach ([
            'themes' => ['review_themes', fn (): array => $this->reviewThemes->analyze($sample, (string) ($business['category'] ?? ''))],
            'reply_drafts' => ['review_replies', fn (): array => $this->replyDrafts->draft($sample, (string) ($business['business_name'] ?? ''), (string) ($business['category'] ?? ''))],
        ] as $key => [$stage, $produce]) {
            $stored = (array) data_get($business, "reviews_activity.{$key}", []);
            $record = $versions->record($stage, $sample);

            if (($stored['status'] ?? null) === 'available' && $versions->matches($stored['record'] ?? null, $stage, $sample)) {
                continue;
            }

            $fresh = $produce();

            // A failed attempt never discards an earlier validated result.
            if (($fresh['status'] ?? null) === 'available' || ($stored['status'] ?? null) !== 'available') {
                $business['reviews_activity'][$key] = [...$fresh, 'record' => $record];
            }
        }

        return $business;
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array{country: string, language: string, locality: string}
     */
    private function marketContext(array $business, string $locationName): array
    {
        $coordinates = $this->coordinates($business);

        return $this->searchIntelligence->resolveContext(
            $business['country_code'] ?? null,
            null,
            $locationName,
            (string) ($business['address'] ?? ''),
            $coordinates[0] ?? null,
            $coordinates[1] ?? null,
        );
    }

    public function buildInternalValidation(ProspectReport $report): ProspectReport
    {
        $this->internalValidation = true;

        try {
            return $this->build($report);
        } finally {
            $this->internalValidation = false;
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function businessDetail(
        ?ProspectSearch $search,
        ?ProspectReport $report,
        string $reference,
        array $candidate,
        float &$providerCost,
        bool $internalValidation = false,
    ): array {
        $estimate = (float) config('services.prospect_intelligence.estimated_detail_cost_usd', 0.0054);
        $callback = function () use ($report, $candidate, $reference, $estimate, $internalValidation): array {
            $this->budgets->reserve($estimate, $reference, internalValidation: $internalValidation);

            try {
                $response = $this->client->businessInfoByIdentityLive(
                    (string) ($candidate['search_context']['city'] ?? $this->locationNameFromAddress($report?->address)),
                    $candidate['place_id'] ?? null,
                    $candidate['cid'] ?? null,
                );
                $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate, $report);

                return $response;
            } catch (Throwable $exception) {
                $this->budgets->settle($reference, null, $report);

                throw $exception;
            }
        };
        $response = $search instanceof ProspectSearch
            ? $this->checkpoints->run($search, $report, 'exact_business_detail', $callback)
            : $this->checkpoints->runWithoutSearch($report, $reference, 'exact_business_detail', $callback);
        $providerCost += $response['cost_usd'] ?? $estimate;
        $items = $this->flattenProviderItems($response['items']);
        $item = $items[0] ?? null;

        if (! is_array($item)) {
            throw new ProspectIntelligenceException('identity_detail_missing', 'The provider did not return the selected public business.');
        }

        $normalized = $this->normalizedBusiness($item, $candidate);
        [$verified, $verificationMethod] = $this->verifyIdentity($candidate, $item, $normalized);

        if (! $verified) {
            throw new ProspectIntelligenceException('identity_mismatch', 'The provider result did not exactly match the selected public listing.');
        }

        $normalized['identity_verification'] = $verificationMethod;

        if ($report instanceof ProspectReport) {
            $report->forceFill(['identity_verification' => $verificationMethod])->save();
        }

        return $normalized;
    }

    /**
     * Attach deterministic sampled review and Google post activity to the
     * public business snapshot. Provider failures are recorded honestly as
     * unavailable rather than failing the whole report.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function addPublicActivity(
        array $business,
        string $reference,
        float &$providerCost,
        bool $internalValidation,
        ?string $resolvedLocationName = null,
        string $language = 'en',
    ): array {
        $placeId = filled($business['place_id'] ?? null) ? (string) $business['place_id'] : null;
        $cid = filled($business['cid'] ?? null) ? (string) $business['cid'] : null;
        $locationName = $resolvedLocationName ?: $this->locationNameFromAddress((string) ($business['address'] ?? ''));

        $business['reviews_activity'] = $this->fetchReviews(
            $locationName,
            $placeId,
            $cid,
            $language,
            $reference.':reviews',
            $providerCost,
            $internalValidation,
        );
        $business['post_activity'] = $this->fetchPosts(
            $locationName,
            $placeId,
            $cid,
            $language,
            $reference.':posts',
            $providerCost,
            $internalValidation,
        );

        return $business;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchReviews(
        string $locationName,
        ?string $placeId,
        ?string $cid,
        string $language,
        string $reference,
        float &$providerCost,
        bool $internalValidation,
        ?string $finishedTaskId = null,
    ): array {
        if ($placeId === null && $cid === null) {
            return $this->unavailableActivity('No exact public identifier was available for review activity.');
        }

        $depth = (int) config('services.prospect_intelligence.review_depth', 50);
        // The provider bills each started block of ten reviews.
        $estimate = (float) config('services.prospect_intelligence.estimated_reviews_cost_usd', 0.00075) * max(1, (int) ceil($depth / 10));

        try {
            if ($finishedTaskId !== null) {
                $response = $this->client->googleReviewsTaskResult($finishedTaskId);
            } else {
                $this->budgets->reserve($estimate, $reference, internalValidation: $internalValidation);
                $response = $this->client->googleReviewsLive($locationName, $placeId, $cid, $language, $depth);
                $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate);
                $providerCost += (float) ($response['cost_usd'] ?? $estimate);
            }

            $wrapper = (array) (($response['items'] ?? [])[0] ?? []);

            return [
                ...$this->publicActivity->reviews($this->flattenActivityItems((array) ($response['items'] ?? []))),
                'retrieval' => [
                    'requested_depth' => $depth,
                    'sort_by' => 'newest',
                    'language' => $language,
                    'location_name' => $locationName,
                    'requested_place_id' => $placeId,
                    'listing_title' => $wrapper['title'] ?? null,
                    'listing_place_id' => $wrapper['place_id'] ?? null,
                    'listing_cid' => $wrapper['cid'] ?? null,
                    'listing_reviews_count' => $wrapper['reviews_count'] ?? null,
                    'cost_usd' => $response['cost_usd'] ?? null,
                    'task_id' => $response['task_id'] ?? null,
                    'retrieved_at' => now()->toIso8601String(),
                ],
            ];
        } catch (Throwable $exception) {
            $this->settleQuietly($reference);

            return $this->unavailableActivity('Recent review activity was not observed: '.mb_substr($exception->getMessage(), 0, 160));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchPosts(
        string $locationName,
        ?string $placeId,
        ?string $cid,
        string $language,
        string $reference,
        float &$providerCost,
        bool $internalValidation,
    ): array {
        if ($placeId === null && $cid === null) {
            return $this->unavailablePosts('No exact public identifier was available for post activity.');
        }

        $estimate = (float) config('services.prospect_intelligence.estimated_posts_cost_usd', 0.00225);

        try {
            $this->budgets->reserve($estimate, $reference, internalValidation: $internalValidation);
            $response = $this->client->googleMyBusinessUpdatesLive($locationName, $placeId, $cid, $language);
            $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate);
            $providerCost += (float) ($response['cost_usd'] ?? $estimate);

            return $this->publicActivity->posts($this->flattenActivityItems((array) ($response['items'] ?? [])));
        } catch (Throwable $exception) {
            $this->settleQuietly($reference);

            return $this->unavailablePosts('Google post activity was not observed: '.mb_substr($exception->getMessage(), 0, 160));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableActivity(string $reason): array
    {
        return [
            'observed' => false,
            'sampled_count' => 0,
            'latest_review_age_days' => null,
            'reviews_last_90_days' => 0,
            'observed_owner_replies' => 0,
            'reply_rate_percent' => null,
            'average_reply_delay_days' => null,
            'unanswered_count' => 0,
            'recent' => [],
            'limitations' => [$reason],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailablePosts(string $reason): array
    {
        return [
            'observed' => false,
            'sampled_count' => 0,
            'latest_post_age_days' => null,
            'recent' => [],
            'limitations' => [$reason],
        ];
    }

    private function settleQuietly(string $reference): void
    {
        try {
            $this->budgets->settle($reference, null);
        } catch (Throwable) {
            // A failed reservation has nothing meaningful to settle.
        }
    }

    /**
     * Reuse the public DataForSEO research engine for an authorized connected
     * audit. Authorized profile data remains authoritative; public research is
     * advisory and never overwrites it. Returns an unavailable result when
     * identity matching or public provider access is not available.
     *
     * @param  array{place_id: ?string, cid: ?string, business_name: string, address: ?string, phone: ?string, website: ?string, category: ?string, location: ?array{latitude: float|int|string|null, longitude: float|int|string|null}, country_code: ?string, language_code: ?string}  $identity
     * @return array{business: array<string, mixed>|null, queries: array<int, string>, sightings: array<int, array<string, mixed>>, competitors: array<int, array<string, mixed>>, visibility: array<string, mixed>, search_demand: array<string, mixed>, management_plan: array<string, mixed>, comparison: array<string, mixed>, competitor_intelligence: array<string, mixed>, cost_usd: float, identity: string, limitations: array<int, string>}
     */
    public function researchConnected(array $identity, string $reference, bool $internalValidation = false): array
    {
        $unavailable = fn (string $reason): array => [
            'business' => null,
            'queries' => [],
            'sightings' => [],
            'competitors' => [],
            'visibility' => ['scope' => 'Public Maps research was not available for this connected audit.', 'queries' => []],
            'search_demand' => ['scope' => 'Country-scoped Google keyword dataset; not local Maps demand.', 'status' => 'unavailable', 'keywords' => []],
            'management_plan' => [],
            'comparison' => [],
            'cost_usd' => 0.0,
            'identity' => 'not_resolved',
            'limitations' => [$reason],
        ];

        if (! $this->client->isConfigured()) {
            return $unavailable('External public research was not available because the public data provider is not configured.');
        }

        if ($internalValidation) {
            try {
                $this->budgets->assertInternalValidationEnabled();
            } catch (Throwable) {
                return $unavailable('External public research was not authorized for internal validation.');
            }
        } elseif (! $this->settings->canRun()) {
            return $unavailable('External public research was not authorized in this environment.');
        }

        $providerCost = 0.0;

        try {
            $business = $this->connectedBusinessDetail($identity, $reference, $providerCost, $internalValidation);
        } catch (Throwable $exception) {
            return $unavailable('The public listing could not be matched confidently, so external research is unavailable: '.mb_substr($exception->getMessage(), 0, 180));
        }

        if ($business === null) {
            return $unavailable('The authorized listing could not be matched to a public listing with confidence.');
        }

        $locationName = $this->connectedLocationName($identity);
        $context = $this->searchIntelligence->resolveContext(
            $identity['country_code'] ?? null,
            $identity['language_code'] ?? null,
            $locationName,
            (string) ($business['address'] ?? (string) ($identity['address'] ?? '')),
        );
        $discovery = $this->searchIntelligence->discoverQueries(
            $business,
            $locationName,
            $context['country'],
            $context['language'],
        );
        $queries = $discovery['queries'];
        $sightings = [];

        foreach ($queries as $query) {
            $sightings[] = $this->mapsSearch(null, null, $reference, $business, $query, $locationName, $providerCost, $internalValidation);
        }

        $competitors = $this->competitors($business, $sightings);
        $visibility = $this->visibility($queries, $sightings, $business, $context['language']);
        // Research and choose the tracked searches before anything is measured.
        $searchDemand = $this->enabledSearchDemand()
            ? $this->searchDemandResearch(
                $business,
                $locationName,
                $context['country'],
                $context['language'],
                $reference.':demand',
                $internalValidation,
                $discovery['intelligence']['candidates'] ?? [],
            )
            : $this->unavailableSearchDemand('Keyword demand research is not enabled for connected audits.');
        $visibility = $this->addGeographicVisibility(
            $business,
            $visibility,
            $this->geoScanQueries($searchDemand, (array) ($discovery['intelligence'] ?? []), $queries),
            $context['language'],
            'geo-scan:'.$reference,
            $internalValidation,
            $providerCost,
            $context['country'],
        );
        $searchDemand = $this->portfolio->freeze($searchDemand, $visibility);
        $comparison = $this->comparison($business, $competitors);
        $competitorIntelligence = $this->competitorIntelligence->analyze(
            null,
            $business,
            $comparison,
            $visibility,
            $searchDemand,
            [],
            (string) $context['language'],
            $locationName,
            'competitor-intelligence:'.$reference,
            $internalValidation,
            $providerCost,
        );

        return [
            'business' => $business,
            'queries' => $queries,
            'sightings' => $sightings,
            'competitors' => $competitors,
            'visibility' => $visibility,
            'local_visibility' => app(LocalVisibilityService::class)->compute($visibility),
            'search_demand' => $searchDemand,
            'search_intelligence' => $discovery['intelligence'],
            'management_plan' => $this->managementPlan($business, $comparison, $visibility, []),
            'comparison' => $comparison,
            'competitor_intelligence' => $competitorIntelligence,
            'cost_usd' => round($providerCost, 6),
            'identity' => (string) ($business['identity_verification'] ?? 'resolved'),
            'limitations' => [],
        ];
    }

    /**
     * Use the structured authorized locality instead of parsing the public
     * address line, so a street name is never treated as a city.
     *
     * @param  array{locality?: ?string, administrative_area?: ?string, postal_code?: ?string, address?: ?string}  $identity
     */
    private function connectedLocationName(array $identity): string
    {
        foreach (['locality', 'administrative_area', 'postal_code'] as $field) {
            if (filled($identity[$field] ?? null)) {
                return (string) $identity[$field];
            }
        }

        return $this->locationNameFromAddress((string) ($identity['address'] ?? ''));
    }

    /**
     * @param  array{place_id: ?string, cid: ?string, business_name: string, address: ?string, phone: ?string, website: ?string, category: ?string, location: ?array{latitude: float|int|string|null, longitude: float|int|string|null}}  $identity
     * @return array<string, mixed>|null
     */
    private function connectedBusinessDetail(array $identity, string $reference, float &$providerCost, bool $internalValidation = false): ?array
    {
        $placeId = filled($identity['place_id'] ?? null) ? (string) $identity['place_id'] : null;
        $cid = filled($identity['cid'] ?? null) ? (string) $identity['cid'] : null;
        $locationName = filled($identity['locality'] ?? null)
            ? (string) $identity['locality']
            : $this->locationNameFromAddress((string) ($identity['address'] ?? ''));

        if ($placeId === null && $cid === null) {
            [$placeId, $cid] = $this->resolveConnectedPlaceId($identity, $locationName, $reference, $providerCost, $internalValidation);

            if ($placeId === null && $cid === null) {
                return null;
            }
        }

        $candidate = [
            'place_id' => $placeId,
            'cid' => $cid,
            'name' => (string) ($identity['business_name'] ?? ''),
            'address' => (string) ($identity['address'] ?? ''),
            'category' => (string) ($identity['category'] ?? ''),
            'search_context' => ['city' => $locationName, 'query' => null],
            'location' => $identity['location'] ?? null,
        ];

        return $this->businessDetail(null, null, $reference, $candidate, $providerCost, $internalValidation);
    }

    /**
     * @param  array{place_id: ?string, cid: ?string, business_name: string, address: ?string, phone: ?string, website: ?string, category: ?string, location: ?array{latitude: float|int|string|null, longitude: float|int|string|null}}  $identity
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveConnectedPlaceId(array $identity, string $locationName, string $reference, float &$providerCost, bool $internalValidation = false): array
    {
        $estimate = (float) config('services.prospect_intelligence.estimated_search_cost_usd', 0.012);
        $budgetReference = $reference.'|identity-search';
        $response = $this->checkpoints->runWithoutSearch(
            null,
            $reference,
            'connected_identity_search',
            function () use ($identity, $locationName, $budgetReference, $estimate, $internalValidation): array {
                $this->budgets->reserve($estimate, $budgetReference, internalValidation: $internalValidation);

                try {
                    $response = $this->client->businessListingsSearchLive(
                        (string) $identity['business_name'],
                        $locationName !== '' ? $locationName : (string) $identity['business_name'],
                        limit: 8,
                        coordinates: $this->identityCoordinates($identity),
                    );
                    $this->budgets->settle($budgetReference, $response['cost_usd'] ?? $estimate);

                    return $response;
                } catch (Throwable $exception) {
                    $this->budgets->settle($budgetReference, null);

                    throw $exception;
                }
            },
        );
        $providerCost += $response['cost_usd'] ?? $estimate;
        $matches = array_values(array_filter(
            $this->flattenProviderItems($response['items']),
            fn (array $item): bool => $this->identityMatcher->matches($identity, $item),
        ));

        if (count($matches) !== 1) {
            return [null, null];
        }

        return [
            filled($matches[0]['place_id'] ?? null) ? (string) $matches[0]['place_id'] : null,
            filled($matches[0]['cid'] ?? null) ? (string) $matches[0]['cid'] : null,
        ];
    }

    /**
     * @param  array{location: ?array{latitude: float|int|string|null, longitude: float|int|string|null}}  $identity
     * @return array{0: float, 1: float}|null
     */
    private function identityCoordinates(array $identity): ?array
    {
        $latitude = data_get($identity, 'location.latitude', data_get($identity, 'location.lat'));
        $longitude = data_get($identity, 'location.longitude', data_get($identity, 'location.lng'));

        return is_numeric($latitude) && is_numeric($longitude)
            ? [(float) $latitude, (float) $longitude]
            : null;
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function mapsSearch(
        ?ProspectSearch $search,
        ?ProspectReport $report,
        string $reference,
        array $business,
        string $query,
        string $locationName,
        float &$providerCost,
        bool $internalValidation = false,
    ): array {
        $estimate = (float) config('services.prospect_intelligence.estimated_maps_cost_usd', 0.002);
        try {
            $callback = function () use ($query, $locationName, $business, $reference, $estimate, $report, $internalValidation): array {
                $this->budgets->reserve($estimate, $reference.':'.hash('sha256', $query), internalValidation: $internalValidation);

                try {
                    $response = $this->client->googleMapsLiveAdvanced(
                        $query,
                        $locationName,
                        depth: (int) config('services.prospect_intelligence.search_depth', 20),
                        coordinates: $this->coordinates($business),
                    );
                    $this->budgets->settle($reference.':'.hash('sha256', $query), $response['cost_usd'] ?? $estimate, $report);

                    return $response;
                } catch (Throwable $exception) {
                    $this->budgets->settle($reference.':'.hash('sha256', $query), null, $report);

                    throw $exception;
                }
            };
            $response = $search instanceof ProspectSearch
                ? $this->checkpoints->run($search, $report, 'maps:'.hash('sha256', $query), $callback)
                : $this->checkpoints->runWithoutSearch($report, $reference, 'maps:'.hash('sha256', $query), $callback);
            $providerCost += $response['cost_usd'] ?? $estimate;

            return [
                'query' => $query,
                'observed_at' => now()->toIso8601String(),
                'items' => collect($this->flattenProviderItems($response['items']))
                    ->filter(fn (array $item): bool => filled($item['title'] ?? null))
                    ->values()
                    ->all(),
            ];
        } catch (Throwable $exception) {
            $providerCost += $estimate;

            return [
                'query' => $query,
                'observed_at' => now()->toIso8601String(),
                'items' => [],
                'status' => 'provider_failure',
                'error' => mb_substr($exception->getMessage(), 0, 300),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function normalizedBusiness(array $item, array $candidate): array
    {
        $rating = is_array($item['rating'] ?? null) ? $item['rating'] : [];

        return [
            'business_name' => (string) ($item['title'] ?? $candidate['name']),
            'address' => (string) ($item['address'] ?? $candidate['address'] ?? ''),
            'category' => (string) ($item['category'] ?? $candidate['category'] ?? ''),
            'rating' => is_numeric($rating['value'] ?? $item['rating'] ?? null)
                ? (float) ($rating['value'] ?? $item['rating'])
                : null,
            'review_count' => is_numeric($rating['votes_count'] ?? $item['votes_count'] ?? null)
                ? (int) ($rating['votes_count'] ?? $item['votes_count'])
                : null,
            'description' => filled($item['description'] ?? null) ? (string) $item['description'] : null,
            'website' => $item['url'] ?? $item['website'] ?? null,
            'phone' => $item['phone'] ?? null,
            'work_hours' => data_get($item, 'work_time.work_hours.timetable', $item['work_hours'] ?? null),
            'services' => (array) ($item['services'] ?? []),
            'current_attributes' => (array) ($item['attribute'] ?? $item['current_attributes'] ?? []),
            'available_attributes' => (array) ($item['available_attributes'] ?? data_get($item, 'attributes.available_attributes', [])),
            'additional_categories' => (array) ($item['additional_categories'] ?? []),
            'total_photos' => is_numeric($item['total_photos'] ?? null) ? (int) $item['total_photos'] : null,
            'photo_urls' => array_values((array) ($item['photos'] ?? data_get($item, 'main_image', []))),
            'rating_distribution' => (array) ($item['rating_distribution'] ?? []),
            'place_topics' => (array) ($item['place_topics'] ?? []),
            'business_urls' => (array) ($item['urls'] ?? []),
            'place_id' => filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null,
            'cid' => filled($item['cid'] ?? null) ? (string) $item['cid'] : null,
            'category_ids' => (array) ($item['category_ids'] ?? []),
            'feature_id' => filled($item['feature_id'] ?? null) ? (string) $item['feature_id'] : null,
            'contact_url' => filled($item['contact_url'] ?? null) ? (string) $item['contact_url'] : null,
            'book_online_url' => filled($item['book_online_url'] ?? null) ? (string) $item['book_online_url'] : null,
            'logo' => filled($item['logo'] ?? null) ? (string) $item['logo'] : null,
            'main_image' => filled($item['main_image'] ?? null) ? (string) $item['main_image'] : null,
            'snippet' => filled($item['snippet'] ?? null) ? (string) $item['snippet'] : null,
            'unavailable_attributes' => (array) data_get($item, 'attributes.unavailable_attributes', []),
            'people_also_search' => (array) ($item['people_also_search'] ?? []),
            'popular_times' => $item['popular_times'] ?? null,
            'local_business_links' => (array) ($item['local_business_links'] ?? []),
            'price_level' => $item['price_level'] ?? null,
            'hotel_rating' => $item['hotel_rating'] ?? null,
            'location' => $candidate['location'] ?? ($item['location'] ?? null),
            'country_code' => data_get($item, 'address_info.country_code'),
            'is_claimed' => $item['is_claimed'] ?? null,
            'observed_at' => now()->toIso8601String(),
            'source' => 'public_observation',
            'capability_matrix' => [
                'public_observation' => 'available',
                'current_attributes' => $item['attribute'] ?? $item['current_attributes'] ?? null,
                'available_attributes' => $item['available_attributes'] ?? data_get($item, 'attributes.available_attributes'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $normalized
     * @return array{0: bool, 1: string}
     */
    private function verifyIdentity(array $candidate, array $item, array &$normalized): array
    {
        $selectedPlaceId = filled($candidate['place_id'] ?? null) ? (string) $candidate['place_id'] : null;
        $selectedCid = filled($candidate['cid'] ?? null) ? (string) $candidate['cid'] : null;
        $observedPlaceId = filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null;
        $observedCid = filled($item['cid'] ?? null) ? (string) $item['cid'] : null;
        $nameMatches = $this->normalize((string) ($candidate['name'] ?? ''))
            === $this->normalize((string) ($item['title'] ?? ''));
        $addressMatches = $this->normalize((string) ($candidate['address'] ?? ''))
            === $this->normalize((string) ($item['address'] ?? ''));

        if ($selectedPlaceId !== null && $observedPlaceId !== null) {
            $verified = hash_equals($selectedPlaceId, $observedPlaceId);
            $method = 'place_id_exact';
        } elseif ($selectedCid !== null && $observedCid !== null) {
            $verified = hash_equals($selectedCid, $observedCid);
            $method = 'cid_exact';
        } else {
            $verified = $nameMatches && $addressMatches;
            $method = 'name_address_corroborated';
        }

        if ($verified) {
            $normalized['place_id'] = $selectedPlaceId ?? $observedPlaceId;
            $normalized['cid'] = $selectedCid ?? $observedCid;
        }

        return [$verified, $method];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function queries(array $business, string $locationName, string $language = 'en', string $country = 'United States'): array
    {
        $category = trim((string) ($business['category'] ?? ''));
        $city = trim($locationName);

        if ($category === '' || $city === '') {
            return [];
        }

        return $this->searchIntelligence->localizedQueries($business, $city, $country, $language);
    }

    /**
     * A selectable Google service is a genuine offering, not an attribute,
     * booking action, facility feature or website navigation label. Attribute
     * and navigation terms must never become ranking keywords.
     */
    private function isServiceQueryable(string $name): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $name)));
        $terms = [
            'appointment', 'appointments', 'book', 'booking', 'reservation', 'reservations', 'order online',
            'wifi', 'wi-fi', 'parking', 'free parking', 'patio', 'outdoor seating', 'wheelchair', 'accessible',
            'restroom', 'restrooms', 'credit cards', 'debit cards', 'contactless', 'delivery', 'takeout',
            'takeaway', 'pickup', 'curbside', 'dine-in', 'dine in', 'languages', 'breakfast', 'lunch',
            'dinner', 'happy hour', 'gift cards', 'loyalty', 'drive-thru', 'drive thru', 'tv', 'seating',
            'pet-friendly', 'dogs allowed',
        ];

        if ($value === '' || in_array($value, $terms, true)) {
            return false;
        }

        return ! collect($terms)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    /**
     * Fill missing competitor distances for a new report made from an older
     * analysis, using Maps results already held. A listing must match on both
     * name and address, so another branch is never measured by mistake.
     * Nothing is bought and the older report is not written.
     *
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function withRecordedDistances(array $comparison, array $business): array
    {
        $from = $this->coordinates($business);
        $key = fn (array $listing, string $name): string => mb_strtolower(trim((string) ($listing[$name] ?? ''))).'|'.mb_strtolower(trim((string) ($listing['address'] ?? '')));
        $missing = [];

        foreach ((array) ($comparison['competitors'] ?? []) as $index => $competitor) {
            if (! is_numeric($competitor['distance_meters'] ?? null) && filled($competitor['address'] ?? null)) {
                $missing[$key($competitor, 'name')][] = $index;
            }
        }

        if ($from === null || $missing === []) {
            return $comparison;
        }

        $calls = ProspectProviderCall::query()->where('operation', 'like', 'maps:%')->whereNotNull('result')->select(['id', 'result']);

        foreach ($calls->lazyById(50) as $call) {
            foreach ($this->flattenProviderItems((array) data_get($call->result, 'items', [])) as $item) {
                $match = $key($item, 'title');
                $distance = isset($missing[$match]) ? $this->distanceMeters($from, $item) : null;

                if ($distance === null) {
                    continue;
                }

                foreach ($missing[$match] as $index) {
                    $comparison['competitors'][$index]['distance_meters'] = $distance;
                }

                unset($missing[$match]);
            }

            if ($missing === []) {
                break;
            }
        }

        return $comparison;
    }

    /**
     * Straight-line distance, only when both coordinates are known.
     *
     * @param  array{0: float, 1: float}|null  $from
     * @param  array<string, mixed>  $item
     */
    private function distanceMeters(?array $from, array $item): ?int
    {
        if ($from === null || ! is_numeric($item['latitude'] ?? null) || ! is_numeric($item['longitude'] ?? null)) {
            return null;
        }

        [$latitude, $longitude] = [deg2rad((float) $from[0]), deg2rad((float) $from[1])];
        [$toLatitude, $toLongitude] = [deg2rad((float) $item['latitude']), deg2rad((float) $item['longitude'])];
        $half = sin(($toLatitude - $latitude) / 2) ** 2 + cos($latitude) * cos($toLatitude) * sin(($toLongitude - $longitude) / 2) ** 2;

        return (int) round(12742000 * asin(sqrt($half)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $sightings
     * @return array<int, array<string, mixed>>
     */
    private function competitors(array $business, array $sightings): array
    {
        $aggregated = [];

        foreach ($sightings as $sighting) {
            foreach ($sighting['items'] as $position => $item) {
                if ($this->sameBusiness($business, $item)) {
                    continue;
                }

                if (! $this->comparableCategory($business, $item)) {
                    continue;
                }

                $rating = is_array($item['rating'] ?? null) ? $item['rating'] : [];
                $key = filled($item['place_id'] ?? null)
                    ? 'place:'.$item['place_id']
                    : (filled($item['cid'] ?? null)
                        ? 'cid:'.$item['cid']
                        : 'name:'.$this->normalize((string) ($item['title'] ?? '')).'|'.$this->normalize((string) ($item['address'] ?? '')));

                if (! isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'name' => (string) ($item['title'] ?? ''),
                        'address' => (string) ($item['address'] ?? ''),
                        'category' => (string) ($item['category'] ?? ''),
                        'description' => filled($item['description'] ?? null) ? (string) $item['description'] : null,
                        'rating' => is_numeric($rating['value'] ?? $item['rating'] ?? null)
                            ? (float) ($rating['value'] ?? $item['rating'])
                            : null,
                        'review_count' => is_numeric($rating['votes_count'] ?? $item['votes_count'] ?? null)
                            ? (int) ($rating['votes_count'] ?? $item['votes_count'])
                            : null,
                        'place_id' => $item['place_id'] ?? null,
                        'cid' => $item['cid'] ?? null,
                        'best_position' => (int) ($item['rank_group'] ?? $item['rank_absolute'] ?? $position + 1),
                        'distance_meters' => $this->distanceMeters($this->coordinates($business), $item),
                        'queries' => [],
                    ];
                }

                $aggregated[$key]['best_position'] = min(
                    $aggregated[$key]['best_position'],
                    (int) ($item['rank_group'] ?? $item['rank_absolute'] ?? $position + 1),
                );
                $aggregated[$key]['queries'][] = $sighting['query'];
            }
        }

        $targetCategory = $this->normalize((string) ($business['category'] ?? ''));
        $targetCity = $this->city((string) ($business['address'] ?? ''));
        $competitors = array_values($aggregated);
        $seenNames = [];
        $competitors = array_values(array_filter($competitors, function (array $competitor) use (&$seenNames): bool {
            $name = $this->normalize((string) $competitor['name']);

            if ($name === '' || isset($seenNames[$name])) {
                return false;
            }

            $seenNames[$name] = true;

            return true;
        }));
        usort($competitors, function (array $left, array $right) use ($targetCategory, $targetCity): int {
            $score = fn (array $item): int => (
                $targetCategory !== '' && $this->normalize((string) $item['category']) === $targetCategory ? 100 : 0
            ) + (
                $targetCity !== '' && $targetCity === $this->city((string) $item['address']) ? 20 : 0
            ) + count(array_unique($item['queries'])) * 5;
            $comparison = $score($right) <=> $score($left);

            return $comparison !== 0 ? $comparison : $left['best_position'] <=> $right['best_position'];
        });

        return array_map(function (array $competitor) use ($targetCity): array {
            $competitor['queries'] = array_values(array_unique($competitor['queries']));
            $competitor['selection_reason'] = 'Observed with category and market overlap across '
                .count($competitor['queries']).' sampled customer-intent '
                .(count($competitor['queries']) === 1 ? 'query' : 'queries').'.';
            $competitor['selection_evidence'] = [
                'category' => $competitor['category'],
                'description_present' => filled($competitor['description'] ?? null),
                'same_market' => $targetCity !== '' && $targetCity === $this->city((string) $competitor['address']),
                'sampled_queries' => $competitor['queries'],
            ];

            return $competitor;
        }, array_slice($competitors, 0, max(0, min(3, (int) config('services.prospect_intelligence.competitor_limit', 3)))));
    }

    /**
     * @param  array<int, string>  $queries
     * @param  array<int, array<string, mixed>>  $sightings
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function visibility(array $queries, array $sightings, array $business, string $language = 'en'): array
    {
        $results = [];

        foreach ($queries as $index => $query) {
            $items = (array) ($sightings[$index]['items'] ?? []);
            $position = null;

            foreach ($items as $itemIndex => $item) {
                if ($this->sameBusiness($business, $item)) {
                    $position = (int) ($item['rank_group'] ?? $item['rank_absolute'] ?? $itemIndex + 1);
                    break;
                }
            }

            $providerFailure = filled($sightings[$index]['error'] ?? null);
            $results[] = [
                'query' => $query,
                'search_origin' => 'Google Maps via DataForSEO',
                'language_code' => $language,
                'observed_at' => $sightings[$index]['observed_at'] ?? now()->toIso8601String(),
                'depth' => (int) config('services.prospect_intelligence.search_depth', 20),
                'position' => $position,
                'status' => $providerFailure
                    ? 'provider_failure'
                    : ($position === null ? 'not_observed_within_sampled_depth' : 'observed'),
                'error' => $sightings[$index]['error'] ?? null,
            ];
        }

        return [
            'scope' => 'Sampled Google Maps search positions; not a universal ranking.',
            'queries' => $results,
        ];
    }

    /**
     * The distinct customer-need terms selected by keyword intelligence are the
     * terms that get a geographic scan; a single category discovery query is the
     * only fallback when no verified tracking term exists.
     *
     * @param  array<string, mixed>  $searchDemand
     * @param  array<string, mixed>  $intelligence
     * @param  array<int, string>  $templateQueries
     * @return array<int, string>
     */
    private function geoScanQueries(array $searchDemand, array $intelligence, array $templateQueries): array
    {
        $candidates = (array) ($searchDemand['geo_tracking_candidates'] ?? []);

        if ($candidates === []) {
            $candidates = (array) ($intelligence['geo_tracking_candidates'] ?? []);
        }

        $keywords = collect($candidates)
            ->map(fn ($candidate): string => trim((string) (is_array($candidate) ? ($candidate['keyword'] ?? '') : '')))
            ->filter()
            ->unique(fn (string $keyword): string => mb_strtolower($keyword))
            ->take(3)
            ->values()
            ->all();

        if ($keywords !== []) {
            return $keywords;
        }

        // No verified tracking term: measure one explicitly labelled category
        // discovery query instead of three generic templates.
        return array_slice($templateQueries, 0, 1);
    }

    /**
     * Bounded automatic geographic scan for the top commercial keywords.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $visibility
     * @param  array<int, string>  $queries
     * @return array<string, mixed>
     */
    private function addGeographicVisibility(
        array $business,
        array $visibility,
        array $queries,
        string $language,
        string $reference,
        bool $internalValidation,
        float &$providerCost,
        ?string $country = null,
        ?int $radiusMetersOverride = null,
    ): array {
        $coordinates = $this->coordinates($business);

        if ($coordinates === null || $queries === []) {
            return $visibility;
        }

        $locationName = $this->locationNameFromAddress((string) ($business['address'] ?? ''));
        $scans = [];
        $profile = app(LocalVisibilityService::class)->scanProfile($business);
        $historical = collect((array) ($visibility['geographic'] ?? []));
        // Historical grid sizes stay in history; every new full scan uses the current canonical profile.
        $gridColumns = (int) $profile['grid_columns'];
        $gridRows = (int) $profile['grid_rows'];

        foreach (array_slice($queries, 0, 3) as $query) {
            $prior = $historical->firstWhere('keyword', $query);
            $radiusMeters = is_numeric(data_get($prior, 'radius_meters'))
                ? (int) data_get($prior, 'radius_meters')
                : ($radiusMetersOverride ?? (int) $profile['radius_meters']);

            $scans[] = $this->geographicScan->scan(
                $query,
                $locationName !== '' ? $locationName : $query,
                $coordinates,
                $business,
                $language,
                radiusMeters: $radiusMeters,
                depth: (int) config('services.prospect_intelligence.geo_scan_max_depth', 20),
                internalValidation: $internalValidation,
                reference: $reference.':'.hash('sha256', $query),
                gridColumns: $gridColumns,
                gridRows: $gridRows,
                country: $country,
            );
        }

        $visibility['geographic'] = $scans;
        $providerCost += (float) collect($scans)->sum(fn (array $scan): float => (float) ($scan['cost_usd'] ?? 0));

        return $visibility;
    }

    private function enabledSearchDemand(): bool
    {
        return (bool) config('services.prospect_intelligence.search_demand_enabled', false);
    }

    /**
     * Constrain the preliminary portfolio to the priority searches the owner
     * accepted or edited. Demand figures are preserved; nothing is invented.
     *
     * @param  array<string, mixed>  $searchDemand
     * @param  array<int, string>  $selectedKeywords
     * @return array<string, mixed>
     */
    private function applySelectedSearchFocus(array $searchDemand, array $selectedKeywords): array
    {
        $selected = array_values(array_filter(array_map(
            fn (string $keyword): string => mb_strtolower(trim($keyword)),
            $selectedKeywords,
        ), fn (string $keyword): bool => $keyword !== ''));

        if ($selected === []) {
            return $searchDemand;
        }

        $matches = fn (string $keyword): bool => in_array(mb_strtolower(trim($keyword)), $selected, true);
        $filter = function (array $rows) use ($matches): array {
            return array_values(array_filter($rows, fn (mixed $row): bool => is_array($row) && $matches((string) ($row['keyword'] ?? ''))));
        };

        $acquisition = $filter((array) data_get($searchDemand, 'acquisition_keywords', []));
        $tracking = $filter((array) data_get($searchDemand, 'geo_tracking_candidates', []));

        if ($tracking === []) {
            $tracking = array_map(fn (string $keyword): array => ['keyword' => $keyword], $selected);
        }

        return [
            ...$searchDemand,
            'acquisition_keywords' => $acquisition,
            'keywords' => $acquisition,
            'geo_tracking_candidates' => $tracking,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function publicStages(): array
    {
        return [
            'queued' => 'Audit queued',
            'acquiring_business_profile' => 'Acquiring business profile',
            'collecting_public_activity' => 'Collecting public activity and reviews',
            'researching_search_focus' => 'Researching search focus',
            'measuring_local_visibility' => 'Measuring Google Maps visibility',
            'comparing_competitors' => 'Comparing relevant competitors',
            'generating_ai_insights' => 'Generating AI business insights',
            'preparing_improvements' => 'Preparing profile improvements',
            'constructing_report' => 'Constructing the growth report',
        ];
    }

    /**
     * @return array{current: ?string, updated_at: string, stages: array<int, array{key: string, label: string, status: string}>}
     */
    private function initialPublicProgress(): array
    {
        return $this->publicProgressSnapshot(null, complete: ['queued']);
    }

    /**
     * @param  array<int, string>  $complete
     * @param  array<int, string>  $skip
     */
    private function setPublicProgress(ProspectReport $report, ?string $current, array $complete = [], array $skip = []): void
    {
        $report->forceFill([
            'progress' => $this->publicProgressSnapshot($current, $complete, $skip, $report->progress),
        ])->save();
    }

    /**
     * @param  array<int, string>  $complete
     * @param  array<int, string>  $skip
     * @return array{current: ?string, updated_at: string, stages: array<int, array{key: string, label: string, status: string}>}
     */
    private function publicProgressSnapshot(?string $current, array $complete = [], array $skip = [], mixed $previous = null): array
    {
        $definitions = $this->publicStages();
        $map = [];

        foreach ((array) (is_array($previous) ? ($previous['stages'] ?? []) : []) as $stage) {
            if (is_array($stage) && isset($stage['key'])) {
                $map[$stage['key']] = $stage;
            }
        }

        $now = now()->toIso8601String();

        foreach ($complete as $key) {
            $map[$key] = ['key' => $key, 'label' => $definitions[$key] ?? $key, 'status' => 'completed', 'at' => $now];
        }

        foreach ($skip as $key) {
            $map[$key] = ['key' => $key, 'label' => $definitions[$key] ?? $key, 'status' => 'skipped', 'at' => $now];
        }

        if ($current !== null && isset($definitions[$current])) {
            $map[$current] = ['key' => $current, 'label' => $definitions[$current], 'status' => 'active', 'at' => $now];
        }

        $stages = [];

        foreach (array_keys($definitions) as $key) {
            $stages[] = $map[$key] ?? ['key' => $key, 'label' => $definitions[$key], 'status' => 'pending'];
        }

        return [
            'current' => $current,
            'updated_at' => $now,
            'stages' => $stages,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableSearchDemand(string $reason): array
    {
        return [
            'scope' => 'Country-scoped Google keyword dataset; not local Maps demand.',
            'status' => 'unavailable',
            'keywords' => [],
            'limitations' => [$reason],
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function searchDemandResearch(
        array $business,
        string $locality,
        string $country,
        string $language,
        string $reference,
        bool $internalValidation = false,
        array $aiGeneratedQueries = [],
        array $comprehensive = [],
    ): array {
        $estimate = (float) config('services.prospect_intelligence.estimated_keywords_cost_usd', 0.05)
            + (float) config('services.prospect_intelligence.estimated_ads_volume_cost_usd', 0.09);

        try {
            $this->budgets->reserve($estimate, $reference, internalValidation: $internalValidation);
        } catch (Throwable $exception) {
            return $this->unavailableSearchDemand('Keyword demand was not authorized: '.mb_substr($exception->getMessage(), 0, 180));
        }

        $portfolio = null;

        try {
            $researchBusiness = $business;

            if (filled($comprehensive['service_inventory'] ?? null)) {
                $researchBusiness['service_inventory'] = $comprehensive['service_inventory'];
            }

            return $portfolio = $this->keywordIntelligence->buildPortfolio(
                $researchBusiness,
                $locality,
                $country,
                $language,
                $reference,
                $aiGeneratedQueries,
            );
        } finally {
            $actual = data_get($portfolio, 'research.provider_cost_usd');
            $this->budgets->settle($reference, is_numeric($actual) ? (float) $actual : null);
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comprehensive
     * @param  array<string, mixed>  $enrichment
     * @return array<string, mixed>|null
     */
    private function businessUnderstanding(
        ProspectReport $report,
        array $business,
        array $comprehensive,
        array $enrichment = [],
    ): ?array {
        $promptAudit = $this->comprehensiveAudit->promptPayload($comprehensive);

        return $this->businessUnderstanding->analyze(
            $report,
            'public',
            $this->compactPublicObservation($business),
            $promptAudit['website_evidence'] ?? [],
            Arr::only($promptAudit, ['registry_version', 'coverage_summary', 'coverage_ledger', 'limitations']),
            $enrichment,
            $this->internalValidation,
        );
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @param  array<string, mixed>  $deterministic
     * @return array<int, array<string, mixed>>
     */
    private function managementPlan(array $business, array $comparison, array $visibility, array $deterministic): array
    {
        return $this->managementPlans->build($business, $comparison, $visibility, $deterministic);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $competitors
     * @param  array<string, mixed>  $comprehensive
     * @return array{strengths: array<int, string>, opportunities: array<int, array<string, mixed>>, limitations: array<int, string>}
     */
    private function opportunities(array $business, array $competitors, array $comprehensive): array
    {
        $strengths = [];
        $opportunities = [];
        $limitations = [
            'This is a public-data snapshot and cannot confirm private profile settings or ownership.',
            'Google Maps positions vary by location, language, device and time.',
        ];

        if (filled($business['category'] ?? null)) {
            $strengths[] = 'A public business category is visible.';
        }
        if (filled($business['website'] ?? null)) {
            $strengths[] = 'A public website is present.';
        }
        if (filled($business['phone'] ?? null)) {
            $strengths[] = 'A public phone number is present.';
        }
        if (is_array($business['work_hours'] ?? null) && $business['work_hours'] !== []) {
            $strengths[] = 'Opening hours are visible in the public data.';
        }
        if ((float) ($business['rating'] ?? 0) >= 4.5 && (int) ($business['review_count'] ?? 0) >= 10) {
            $strengths[] = 'The public rating and review volume provide useful trust signals.';
        }

        if (blank($business['description'] ?? null)) {
            $opportunities[] = [
                'title' => 'Add a clear business description',
                'field' => 'description',
                'action_key' => 'confirm_business_description',
                'observed' => 'A business description was not present in the selected public data.',
                'comparison' => $this->descriptionComparison($competitors),
                'why_it_matters' => 'A clear description helps prospective customers understand the real services and focus of the business.',
                'improvement' => 'Confirm the core services and write a concise, factual description within Google’s 750-character limit.',
                'greplio_can_help' => 'After connection, I can draft and validate an owner-approved description.',
                'requires_confirmation' => true,
                'evidence_keys' => ['public_observation.description'],
            ];
        }

        if (blank($business['work_hours'] ?? null)) {
            $opportunities[] = [
                'title' => 'Verify publicly visible opening hours',
                'field' => 'regular_hours',
                'action_key' => 'confirm_opening_hours',
                'observed' => 'Opening hours were not available in the selected public data.',
                'comparison' => 'Unavailable fields are not treated as proof that the management setting is missing.',
                'why_it_matters' => 'Accurate hours help customers decide when to visit and reduce avoidable uncertainty.',
                'improvement' => 'Confirm the current regular hours before any update is proposed.',
                'greplio_can_help' => 'After connection, I can compare the authorized profile and request only the minimum confirmation needed.',
                'requires_confirmation' => true,
                'evidence_keys' => ['public_observation.work_hours'],
            ];
        }

        $reviewComparison = $this->reviewCountComparison($business, $competitors);
        if ($reviewComparison !== null && $reviewComparison['target'] < $reviewComparison['competitor_median']) {
            $opportunities[] = [
                'title' => 'Strengthen genuine review momentum',
                'field' => 'reviews',
                'action_key' => null,
                'observed' => 'The business has '.$reviewComparison['target'].' public reviews in this snapshot.',
                'comparison' => 'The median review count among the selected comparators is '.$reviewComparison['competitor_median'].'.',
                'why_it_matters' => 'Review count can contribute to customer confidence and profile prominence, but it does not guarantee ranking or revenue.',
                'improvement' => 'Use a neutral review-request process without gating, incentives or pressure.',
                'greplio_can_help' => 'A future managed workflow can help the business request reviews fairly from genuine customers.',
                'requires_confirmation' => true,
                'evidence_keys' => ['deterministic_comparison.review_count'],
            ];
        }

        foreach ((array) ($comprehensive['opportunities'] ?? []) as $opportunity) {
            $alreadyRepresented = collect($opportunities)->contains(fn (array $existing): bool => ($existing['field'] ?? null) === ($opportunity['field'] ?? null)
                && ($existing['action_key'] ?? null) === ($opportunity['action_key'] ?? null));

            if ($alreadyRepresented) {
                continue;
            }

            $opportunities[] = [
                'title' => (string) ($opportunity['title'] ?? 'Profile improvement opportunity'),
                'field' => (string) ($opportunity['field'] ?? ''),
                'action_key' => $opportunity['action_key'] ?? null,
                'observed' => $this->displayProposed($opportunity['current_value'] ?? 'A relevant profile state needs review.'),
                'comparison' => 'This finding comes from the audited public profile or the business’s own website, not from an unverified competitor assumption.',
                'why_it_matters' => (string) ($opportunity['why_it_matters'] ?? ''),
                'improvement' => filled($opportunity['proposed_value'] ?? null)
                    ? $this->displayProposed($opportunity['proposed_value'])
                    : 'Greplio can investigate the exact opportunity and ask for only the information that cannot be verified safely.',
                'greplio_can_help' => 'After connection, I can validate the authorized profile, prepare the exact change and wait for your approval.',
                'requires_confirmation' => (bool) ($opportunity['requires_customer_input'] ?? true),
                'evidence_keys' => array_values((array) ($opportunity['evidence_keys'] ?? [])),
                'confidence' => $opportunity['confidence'] ?? 'medium',
                'impact_category' => $opportunity['impact_category'] ?? 'customer_experience',
            ];
        }

        if ($competitors === []) {
            $limitations[] = 'No comparable local businesses were selected from the sampled Maps results, so no competitor comparison is claimed.';
        }
        if ($strengths === []) {
            $strengths[] = 'The public listing was found with enough identity information to perform this review.';
        }

        return [
            'strengths' => array_values(array_unique($strengths)),
            'opportunities' => array_values($opportunities),
            'limitations' => $limitations,
        ];
    }

    private function displayProposed(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            if (isset($value['services']) && is_array($value['services'])) {
                return implode(', ', array_map('strval', $value['services']));
            }

            if (isset($value['text'])) {
                return (string) $value['text'];
            }

            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $competitors
     * @return array<string, mixed>
     */
    private function comparison(array $business, array $competitors): array
    {
        $reviewComparison = $this->reviewCountComparison($business, $competitors);

        return [
            'business' => [
                'rating' => $business['rating'] ?? null,
                'review_count' => $business['review_count'] ?? null,
                'description_present' => filled($business['description'] ?? null),
                'hours_present' => filled($business['work_hours'] ?? null),
            ],
            'competitors' => array_map(fn (array $competitor): array => [
                'name' => $competitor['name'],
                'address' => $competitor['address'],
                'category' => $competitor['category'],
                'rating' => $competitor['rating'],
                'review_count' => $competitor['review_count'],
                'sampled_best_position' => $competitor['best_position'],
                'selection_reason' => $competitor['selection_reason'],
                // Absent rather than null, so stored comparisons are unchanged.
                ...(is_numeric($competitor['distance_meters'] ?? null) ? ['distance_meters' => (int) $competitor['distance_meters']] : []),
            ], $competitors),
            'review_count' => $reviewComparison,
            'scope' => count($competitors) > 0
                ? 'Compared with '.count($competitors).' other public business listing(s).'
                : 'No comparable competitor comparison was available.',
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $visibility
     * @param  array<string, mixed>  $deterministic
     * @param  array<string, mixed>  $comprehensive
     * @return array{mode: string, summary: string, strengths: array<int, string>, opportunities: array<int, array<string, mixed>>, limitations: array<int, string>, prompt_id: int|null, prompt_version: int|null, knowledge_id: int|null, knowledge_version: int|null, execution_id: int|null, input_tokens: int|null, output_tokens: int|null, ai_cost: float|null}
     */
    private function prioritize(
        ProspectReport $report,
        array $business,
        array $comparison,
        array $visibility,
        array $deterministic,
        array $comprehensive,
        string $language = 'en',
    ): array {
        // Derived text must describe the current measurement only.
        $visibility = app(LocalVisibilityService::class)->currentMeasurement($visibility);
        $fallback = [
            'mode' => 'deterministic_fallback',
            'summary' => count($deterministic['opportunities']) > 0
                ? 'I found evidence-backed profile opportunities to review.'
                : 'The public profile has no substantial immediate weakness in the information I could verify.',
            'prompt_id' => null,
            'prompt_version' => null,
            'knowledge_id' => null,
            'knowledge_version' => null,
            'execution_id' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'ai_cost' => null,
            ...$deterministic,
        ];

        if (! $this->settings->aiEnabled()) {
            return $fallback;
        }

        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
        $prompt = $feature ? $this->prompts->activeFor($feature, 'opportunity_prioritization') : null;

        if (! $feature instanceof AiBrainFeature || $prompt === null) {
            return $fallback;
        }

        $context = new ProfileAnalysisContext(
            mode: ProfileAnalysisContext::PROSPECT,
            businessName: (string) $business['business_name'],
            authorizedProfile: null,
            publicObservation: $business,
            facts: [['key' => 'public_listing', 'value' => $business, 'verification_status' => 'observed']],
            capabilityMatrix: ['public_profile' => 'available'],
            actionRegistry: [],
            approvedKnowledge: [],
            operation: 'prospect_opportunity_prioritization',
            promptKey: $prompt->key,
            projectedInputTokens: 12000,
            maxOutputTokens: 3000,
            operationCostCap: (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
            allowedFields: ['public_profile'],
            comprehensiveAudit: $comprehensive,
        );
        $sharedComparison = $this->analysis->compare($context);
        $evidenceRegistry = $this->evidence->registry($business, $comparison, $visibility, $comprehensive);
        $allowedEvidence = array_keys($evidenceRegistry);
        $checkpointKey = hash('sha256', 'prospect-ai:'.$report->getKey());
        $inserted = ProspectProviderCall::query()->insertOrIgnore([
            'prospect_search_id' => $report->prospect_search_id,
            'prospect_report_id' => $report->getKey(),
            'operation' => 'ai_prioritization',
            'idempotency_key' => $checkpointKey,
            'status' => 'running',
            'attempt' => 1,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $aiCheckpoint = ProspectProviderCall::query()->where('idempotency_key', $checkpointKey)->firstOrFail();

        if ($inserted === 0) {
            return $aiCheckpoint->status === 'succeeded' && is_array(data_get($aiCheckpoint->result, 'analysis'))
                ? (array) data_get($aiCheckpoint->result, 'analysis')
                : $fallback;
        }

        $promptAudit = $this->comprehensiveAudit->promptPayload($comprehensive);
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => $business['business_name'],
            'public_observation' => $this->compactPublicObservation($business),
            'deterministic_comparison' => [...$sharedComparison, ...$comparison, 'review_count' => $comparison['review_count']],
            'search_visibility' => $visibility,
            'deterministic_opportunities' => $deterministic,
            'allowed_evidence_keys' => $allowedEvidence,
            'approved_knowledge' => $feature->activeKnowledgeVersion()?->content ?? [],
            'comprehensive_audit' => Arr::only(
                $promptAudit,
                ['registry_version', 'coverage_summary', 'coverage_ledger', 'deterministic_opportunities', 'service_opportunities', 'service_inventory', 'field_capability_matrix', 'limitations'],
            ),
            'section_analysis' => $comprehensive['section_analysis'] ?? [],
            'website_evidence' => $promptAudit['website_evidence'] ?? [],
            'report_language' => 'English',
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $prospectAiReference = 'report-ai-prioritization:'.$report->uuid;

        try {
            $this->budgets->reserve(
                (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
                $prospectAiReference,
                'ai',
                internalValidation: $this->internalValidation,
            );
        } catch (Throwable $exception) {
            $aiCheckpoint->forceFill([
                'status' => 'failed',
                'error_code' => 'ai_budget_rejected',
                'error_message' => mb_substr($exception->getMessage(), 0, 240),
                'finished_at' => now(),
            ])->save();

            return $fallback;
        }

        try {
            $reservation = $this->aiBudgets->reserve(
                $feature,
                'prospect_opportunity_prioritization',
                $provider,
                is_string($model) ? $model : null,
                9000,
                projectedInputTokens: 12000,
                operationCap: (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
            );
        } catch (Throwable) {
            $this->budgets->settle($prospectAiReference, 0, $report);
            $aiCheckpoint->forceFill([
                'status' => 'failed',
                'error_code' => 'ai_budget_rejected',
                'finished_at' => now(),
            ])->save();

            return $fallback;
        }

        try {
            $runPrioritization = fn (string $userPrompt, int $tokens = 9000) => $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $userPrompt],
                [
                    'schema' => ProspectIntelligenceSchemas::prioritization(),
                    'schema_name' => 'prospect_opportunity_prioritization',
                    'max_output_tokens' => $tokens,
                    'reasoning_effort' => 'low',
                    'timeout' => 120,
                ],
            );
            $result = $this->runAiWithRetry(
                $feature,
                'prospect_opportunity_prioritization',
                $provider,
                is_string($model) ? $model : null,
                9000,
                12000,
                $reservation,
                fn (int $tokens) => $runPrioritization($parts['user'], $tokens),
            );
            $this->budgets->settle($prospectAiReference, $result->estimatedCost);
            $output = (array) $result->structured;
            $valid = $this->evidence->validPriorityOutput($output, $evidenceRegistry);

            if (! $valid) {
                $rejection = (string) $this->evidence->lastValidationError;
                AiExecution::query()->create([
                    'ai_brain_feature_id' => $feature->getKey(),
                    'ai_brain_prompt_id' => $prompt->getKey(),
                    'ai_knowledge_version_id' => $feature->activeKnowledgeVersion()?->getKey(),
                    'ai_cost_reservation_id' => $reservation->getKey(),
                    'operation' => 'prospect_opportunity_prioritization',
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'status' => 'invalid',
                    'input_summary' => ['report_business' => $business['business_name'], 'attempt' => 1],
                    'output_summary' => ['fallback' => false, 'reason' => $rejection, 'candidate' => $output],
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'estimated_cost' => $result->estimatedCost,
                    'cost_basis' => $reservation->cost_basis,
                    'retention_expires_at' => now()->addDay(),
                ]);
                $reservation = $this->aiBudgets->reserve(
                    $feature,
                    'prospect_opportunity_prioritization',
                    $provider,
                    is_string($model) ? $model : null,
                    9000,
                    projectedInputTokens: 14000,
                    operationCap: (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
                );
                $result = $runPrioritization($parts['user']."\n\nYour previous answer was rejected by validation: {$rejection}. Return the corrected JSON. Keep every sentence qualitative unless each number in it appears in that opportunity's own evidence keys.");
                $this->aiBudgets->settleSuccess($reservation, $result);
                $this->budgets->settle($prospectAiReference, $result->estimatedCost);
                $output = (array) $result->structured;
                $valid = $this->evidence->validPriorityOutput($output, $evidenceRegistry);
            }

            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $feature->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $feature->activeKnowledgeVersion()?->getKey(),
                'ai_cost_reservation_id' => $reservation->getKey(),
                'operation' => 'prospect_opportunity_prioritization',
                'provider' => $result->provider,
                'model' => $result->model,
                'status' => $valid ? 'success' : 'invalid',
                'input_summary' => ['report_business' => $business['business_name']],
                'output_summary' => $valid ? $output : [
                    'fallback' => true,
                    'reason' => $this->evidence->lastValidationError,
                    'candidate' => $output,
                ],
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'retention_expires_at' => now()->addDay(),
            ]);

            $analysis = $valid
                ? [
                    'mode' => 'completed_with_ai',
                    'summary' => (string) $output['summary'],
                    'strengths' => array_slice(array_values(array_map('strval', (array) $output['strengths'])), 0, 5),
                    'opportunities' => $this->backfillDeterministicOpportunities(
                        collect((array) $output['opportunities'])
                            ->map(fn (array $opportunity): ?array => $this->finalizePublicOpportunity(
                                $opportunity,
                                (array) ($promptAudit['website_evidence'] ?? []),
                                $business,
                            ))
                            ->filter()
                            ->values()
                            ->all(),
                        (array) ($deterministic['opportunities'] ?? []),
                    ),
                    'limitations' => array_slice(array_values(array_map('strval', (array) $output['limitations'])), 0, 8),
                    'prompt_id' => $prompt->getKey(),
                    'prompt_version' => $prompt->version,
                    'knowledge_id' => $feature->activeKnowledgeVersion()?->getKey(),
                    'knowledge_version' => $feature->activeKnowledgeVersion()?->version,
                    'execution_id' => $execution->getKey(),
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'ai_cost' => $result->estimatedCost,
                    'effective_prompt' => $parts,
                ]
                : $fallback;
            $aiCheckpoint->forceFill([
                'status' => 'succeeded',
                'result' => ['analysis' => Arr::except($analysis, ['effective_prompt'])],
                'cost_usd' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'finished_at' => now(),
            ])->save();

            return $analysis;
        } catch (Throwable $exception) {
            $this->aiBudgets->settleFailure($reservation, $exception);
            $this->budgets->settle($prospectAiReference, null);
            $aiCheckpoint->forceFill([
                'status' => 'ambiguous',
                'error_code' => $exception instanceof AiBrainException
                    ? $exception->category
                    : 'ai_provider_failure',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(),
            ])->save();

            return $fallback;
        }
    }

    /**
     * Runs one AI call and, when the model returns empty or unparseable output
     * (reasoning can exhaust the token budget), retries once with more output
     * headroom under its own accounted reservation.
     *
     * @param  callable(int): AiProviderResult  $run
     */
    private function runAiWithRetry(
        AiBrainFeature $feature,
        string $operation,
        string $provider,
        ?string $model,
        int $tokens,
        int $projectedInputTokens,
        mixed &$reservation,
        callable $run,
    ): AiProviderResult {
        try {
            $result = $run($tokens);
            $this->aiBudgets->settleSuccess($reservation, $result);

            return $result;
        } catch (AiBrainException $exception) {
            if (! in_array($exception->category, ['empty_response', 'invalid_response'], true)) {
                throw $exception;
            }

            $this->aiBudgets->settleFailure($reservation, $exception);
            $retryTokens = (int) round($tokens * 1.7);
            $reservation = $this->aiBudgets->reserve(
                $feature,
                $operation,
                $provider,
                $model,
                $retryTokens,
                projectedInputTokens: $projectedInputTokens,
                operationCap: (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
            );
            $result = $run($retryTokens);
            $this->aiBudgets->settleSuccess($reservation, $result);

            return $result;
        }
    }

    /**
     * The model prioritizes and rewrites, but must not silently drop a
     * measured finding: any deterministic opportunity whose target field the
     * model did not cover is appended unchanged.
     *
     * @param  array<int, array<string, mixed>>  $aiOpportunities
     * @param  array<int, array<string, mixed>>  $deterministicOpportunities
     * @return array<int, array<string, mixed>>
     */
    private function backfillDeterministicOpportunities(array $aiOpportunities, array $deterministicOpportunities): array
    {
        $key = fn (array $opportunity): string => $this->canonicalOpportunityField(
            (string) ($opportunity['field'] ?? ''),
            mb_strtolower(($opportunity['title'] ?? '').' '.($opportunity['observed'] ?? '')),
        );
        $covered = array_map($key, $aiOpportunities);

        foreach ($deterministicOpportunities as $opportunity) {
            if (! in_array($key($opportunity), $covered, true)) {
                $aiOpportunities[] = $opportunity;
                $covered[] = $key($opportunity);
            }
        }

        return array_slice($aiOpportunities, 0, 12);
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function normalizePublicOpportunity(array $opportunity): array
    {
        $text = mb_strtolower(($opportunity['title'] ?? '').' '.($opportunity['observed'] ?? ''));
        $field = $this->canonicalOpportunityField((string) ($opportunity['field'] ?? ''), $text);
        $action = $this->opportunityAction($field, $text);
        $preparedValue = $this->sanitizePreparedValue($opportunity['prepared_value'] ?? null);
        $preparedServices = $this->sanitizePreparedServices($opportunity['prepared_services'] ?? null);
        $preparedProducts = $this->sanitizePreparedProducts($opportunity['prepared_products'] ?? null);

        return [
            ...$opportunity,
            'field' => $field,
            'action_key' => $action,
            'prepared_value' => $preparedValue,
            'prepared_services' => $preparedServices,
            'prepared_products' => $preparedProducts,
        ];
    }

    private function canonicalOpportunityField(string $rawField, string $text): string
    {
        $raw = mb_strtolower($rawField);

        $trustRaw = $this->rawFieldSupported($raw, $text);

        // Text-first semantic classification only overrides ambiguous model
        // labels (media, services, attributes, empty). It must never hijack a
        // correctly labelled description, hours, phone, website or visibility.
        if (! $trustRaw) {
            if (preg_match('/\b(review|rating|reputation|testimonial)\b/iu', $text) === 1) {
                return 'reviews';
            }

            if (preg_match('/\b(maps|discoverability|visibility|ranking|position)\b/iu', $text) === 1
                && preg_match('/\b(top \d+|sampled|query|queries|depth)\b/iu', $text) === 1) {
                return 'search_visibility';
            }

            if (preg_match('/\b(merchandise|inventory|souvenir|costume|apparel|gift)\w*\b/iu', $text) === 1
                || preg_match('/(?<!services\/)(?<!services )\bproduct\w*\b/iu', $text) === 1) {
                return 'products';
            }

            if (preg_match('/\bservice(?:s)?\s*(?:list|section|menu)\b/iu', $text) === 1) {
                return 'service_list';
            }

            if (preg_match('/\b(wifi|wi-fi|patio|outdoor seating|wheelchair|accessible|parking|credit card|contactless|delivery|pickup|takeout|curbside|reservation|appointment|amenity|amenities)\b/iu', $text) === 1) {
                return 'attributes';
            }
        }

        return match (true) {
            str_contains($raw, 'question') || str_contains($raw, 'q&a') || str_contains($raw, 'q and a') => 'questions_and_answers',
            str_contains($raw, 'description') => 'business_description',
            str_contains($raw, 'product') || str_contains($raw, 'merchandise') => 'products',
            str_contains($raw, 'service') => 'service_list',
            str_contains($raw, 'hour') || str_contains($raw, 'schedule') => 'regular_hours',
            str_contains($raw, 'phone') || str_contains($raw, 'contact') => 'primary_phone',
            str_contains($raw, 'website') || str_contains($raw, 'url') || str_contains($raw, 'link') => 'website',
            str_contains($raw, 'photo') || str_contains($raw, 'media') || str_contains($raw, 'image') => 'media',
            str_contains($raw, 'review') || str_contains($raw, 'rating') => 'reviews',
            str_contains($raw, 'visibility') || str_contains($raw, 'ranking') || str_contains($raw, 'maps') => 'search_visibility',
            str_contains($raw, 'attribute') || str_contains($raw, 'amenit') => 'attributes',
            default => 'public_profile',
        };
    }

    /**
     * A model label is only trusted when the opportunity text actually
     * describes that field. Otherwise a mislabelled review, visibility or
     * description item would be forced into the wrong action.
     */
    private function rawFieldSupported(string $raw, string $text): bool
    {
        return match (true) {
            in_array($raw, ['business_description', 'description'], true) => str_contains($text, 'description'),
            in_array($raw, ['regular_hours', 'hours'], true) => preg_match('/\b(hour|hours|schedule|open|close|sunday|monday|tuesday|wednesday|thursday|friday|saturday)\b/iu', $text) === 1,
            in_array($raw, ['primary_phone', 'phone'], true) => preg_match('/\b(phone|call|contact|number)\b/iu', $text) === 1,
            $raw === 'website' => preg_match('/\b(website|url|link|site|landing page)\b/iu', $text) === 1,
            in_array($raw, ['search_visibility', 'visibility', 'ranking', 'maps'], true) => preg_match('/\b(maps|visibility|ranking|position|query|querie|discover|search)\b/iu', $text) === 1,
            $raw === 'questions_and_answers' => preg_match('/\b(q&a|question|answer)\b/iu', $text) === 1,
            default => false,
        };
    }

    private function opportunityAction(string $field, string $text): ?string
    {
        if (preg_match('/\b(avoid|cleanup|clean up|remove navigation|not a service|navigation label|do not add)\b/iu', $text) === 1) {
            return null;
        }

        return match ($field) {
            'business_description' => 'confirm_business_description',
            'service_list' => 'confirm_services',
            'regular_hours' => 'confirm_opening_hours',
            'primary_phone' => 'confirm_primary_phone',
            'website' => 'confirm_website',
            'media' => 'upload_business_photo',
            'primary_category' => 'confirm_primary_category',
            default => null,
        };
    }

    /**
     * Normalise and filter a public AI opportunity. Unknown, unavailable and
     * retired public data stays out of the customer-facing improvement list;
     * it belongs in the report limitations instead of a task asking the
     * customer to fix a data-provider gap.
     *
     * @param  array<string, mixed>  $opportunity
     * @param  array<string, mixed>  $websiteEvidence
     * @return array<string, mixed>|null
     */
    private function finalizePublicOpportunity(array $opportunity, array $websiteEvidence, array $business): ?array
    {
        $normalized = $this->normalizePublicOpportunity($opportunity);
        $field = (string) ($normalized['field'] ?? '');
        $text = mb_strtolower(
            (string) ($normalized['title'] ?? '')
            .' '.(string) ($normalized['observed'] ?? '')
            .' '.(string) ($normalized['improvement'] ?? ''),
        );

        if ($field === 'questions_and_answers') {
            return null;
        }

        if ($field === 'website' && blank($websiteEvidence['pages'] ?? null)) {
            return null;
        }

        if ((str_contains($text, 'unknown') && str_contains($text, 'unsupported'))
            || str_contains($text, 'marked as unknown')) {
            return null;
        }

        // A missing public phone or website is a provider-data limitation, not
        // proof that the private profile field is missing.
        if (in_array($field, ['primary_phone', 'website'], true)
            && ! filled($normalized['prepared_value'] ?? null)) {
            return null;
        }

        // Pure "avoid non-service website headings" advice is not a prepared
        // improvement. Either prepare the genuine services or omit the item.
        if ($field === 'service_list'
            && ! filled($normalized['prepared_services'] ?? null)
            && preg_match('/\b(avoid|remove|exclude|non-service|heading|navigation|testimonial|promotion)\b/iu', $text) === 1) {
            return null;
        }

        if ($field === 'products' && ! filled($normalized['prepared_products'] ?? null)) {
            return null;
        }

        if ($field === 'regular_hours'
            && ! filled($normalized['prepared_value'] ?? null)
            && preg_match('/\b(not available|not present|were not available)\b/iu', $text) === 1) {
            $normalized['title'] = 'Verify publicly visible opening hours';
            $normalized['improvement'] = 'Confirm the current regular hours before any update is proposed.';
        }

        if ($field === 'business_description' && ! filled($normalized['prepared_value'] ?? null)) {
            $fallback = $this->fallbackDescription($business);
            $missing = preg_match('/\b(not present|missing|empty|not available)\b/iu', $text) === 1;

            if ($fallback !== null) {
                $normalized['prepared_value'] = $fallback;
            }

            $normalized['improvement'] = $missing
                ? 'The public description is missing. After connecting Google, Greplio will finalize this owner-approved description.'
                : 'Greplio will prepare a specific owner-approved description from verified public evidence before any change is proposed.';
        }

        return $normalized;
    }

    /**
     * A deterministic, factual fallback description composed only from the
     * observed business name, category, city and genuine services. It is never
     * invented and keeps a description opportunity useful when the model fails
     * to prepare one.
     *
     * @param  array<string, mixed>  $business
     */
    private function fallbackDescription(array $business): ?string
    {
        $name = trim((string) ($business['business_name'] ?? ''));
        $category = mb_strtolower(trim((string) ($business['category'] ?? '')));

        if ($name === '' || $category === '') {
            return null;
        }

        $city = $this->displayCity((string) ($business['address'] ?? ''), '');
        $lead = $name.' is a '.$category.($city !== '' ? ' in '.$city : '').'.';
        $services = collect((array) ($business['services'] ?? []))
            ->map(fn (mixed $service): string => is_array($service)
                ? trim((string) ($service['name'] ?? ''))
                : trim((string) $service))
            ->filter(fn (string $service): bool => $service !== ''
                && ! $this->isAttributeLikeService($service)
                && ! $this->isNavigationLabel($service))
            ->unique()
            ->take(3)
            ->values()
            ->all();
        $sentence = $lead;

        if ($services !== []) {
            $sentence .= ' Services include '.implode(', ', $services).'.';
        }

        return mb_substr($sentence, 0, 750);
    }

    /**
     * The AI semantically evaluates the fields it actually prioritises. Mark
     * those sections as quality-evaluated so the coverage ledger does not
     * report zero evaluation when the report contains recommendations.
     *
     * @param  array<string, mixed>  $coverageSummary
     * @param  array<int, array<string, mixed>>  $sectionAnalysis
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    private function markQualityEvaluated(array $coverageSummary, array $sectionAnalysis, array $opportunities): array
    {
        $fieldSections = [
            'business_description' => 'Business description',
            'primary_category' => 'Categories',
            'service_list' => 'Services and products',
            'products' => 'Services and products',
            'attributes' => 'Services and products',
            'regular_hours' => 'Opening hours',
            'primary_phone' => 'Contact and conversion',
            'website' => 'Contact and conversion',
            'media' => 'Photos and video',
            'reviews' => 'Reviews and reputation',
        ];
        $evaluated = collect($opportunities)
            ->map(fn (array $opportunity): ?string => $fieldSections[$opportunity['field'] ?? ''] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $sectionAnalysis = collect($sectionAnalysis)
            ->map(function (array $section) use ($evaluated): array {
                if (in_array($section['section'] ?? null, $evaluated, true)) {
                    $section['quality_evaluated'] = max(1, (int) ($section['quality_evaluated'] ?? 0));
                    $section['quality_not_evaluated'] = max(0, (int) ($section['quality_not_evaluated'] ?? 0) - 1);
                }

                return $section;
            })
            ->values()
            ->all();
        $coverageSummary['quality_evaluated_definitions'] = count($evaluated);
        $coverageSummary['quality_not_evaluated_definitions'] = max(
            0,
            (int) ($coverageSummary['assessed_definitions'] ?? 0) - count($evaluated),
        );

        return [$coverageSummary, $sectionAnalysis];
    }

    /**
     * Prepared values are publishable content. They must never leak internal
     * confirmation instructions or read as advice instead of the actual value.
     */
    private function sanitizePreparedValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return $value === null ? null : (string) $value;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = $this->stripConfirmationInstructions($value);

        if ($value === '' || preg_match('/\b(consider|recommend|review|confirm|ensure|we can|greplio)\b/iu', $value) === 1) {
            return null;
        }

        return mb_substr($value, 0, 750);
    }

    /**
     * @return array<int, array{name: string, description: string|null}>|null
     */
    private function sanitizePreparedServices(mixed $services): ?array
    {
        if (! is_array($services)) {
            return null;
        }

        $cleaned = [];

        foreach ($services as $service) {
            if (! is_array($service) || blank($service['name'] ?? null)) {
                continue;
            }

            $name = trim((string) $service['name']);

            if ($this->isAttributeLikeService($name) || $this->isNavigationLabel($name)) {
                continue;
            }

            $description = isset($service['description']) && is_string($service['description'])
                ? $this->stripConfirmationInstructions(trim((string) preg_replace('/\s+/u', ' ', $service['description'])))
                : null;

            if ($description !== null && $this->isEvidenceMeta($description)) {
                continue;
            }

            if (filled($description)
                && (preg_match('/\b(confirm|verify|pending|subject to|tbd|please|ensure)\b/iu', $description) === 1
                    || mb_strlen($description) < 28)) {
                $description = null;
            }

            $cleaned[] = [
                'name' => mb_substr($name, 0, 160),
                'description' => $description !== null && $description !== '' ? mb_substr($description, 0, 240) : null,
            ];
        }

        return $cleaned === [] ? null : $cleaned;
    }

    /**
     * @return array<int, array{name: string, description: string|null}>|null
     */
    private function sanitizePreparedProducts(mixed $products): ?array
    {
        if (! is_array($products)) {
            return null;
        }

        $cleaned = [];

        foreach ($products as $product) {
            if (! is_array($product) || blank($product['name'] ?? null)) {
                continue;
            }

            $name = trim((string) $product['name']);
            $description = isset($product['description']) && is_string($product['description'])
                ? $this->stripConfirmationInstructions(trim((string) preg_replace('/\s+/u', ' ', $product['description'])))
                : null;

            if ($description !== null && $this->isEvidenceMeta($description)) {
                continue;
            }

            if (filled($description)
                && (preg_match('/\b(confirm|verify|pending|subject to|tbd|please|ensure)\b/iu', $description) === 1
                    || mb_strlen($description) < 20)) {
                $description = null;
            }

            $cleaned[] = [
                'name' => mb_substr($name, 0, 160),
                'description' => $description !== null && $description !== '' ? mb_substr($description, 0, 240) : null,
            ];
        }

        return $cleaned === [] ? null : $cleaned;
    }

    private function stripConfirmationInstructions(string $value): string
    {
        $value = (string) preg_replace('/\s*\(?(confirm|verify|please confirm|subject to confirmation|pending confirmation|tbd|to be confirmed|check with)[^.,)]*\)?/iu', '', $value);
        $value = (string) preg_replace('/\s{2,}/u', ' ', $value);

        return trim($value, ' ,;:()');
    }

    private function isEvidenceMeta(string $value): bool
    {
        return preg_match(
            '/\b(referenced on the site|stated as part of|listed under|included among|mentioned in the|available in-store|available at this location|as part of the clinic|as part of the profile)\b/iu',
            $value,
        ) === 1;
    }

    private function isAttributeLikeService(string $name): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $name)));

        $terms = [
            'wifi', 'wi-fi', 'free wifi', 'parking', 'free parking', 'patio', 'patio seating',
            'outdoor seating', 'wheelchair', 'wheelchair accessible', 'accessible entrance', 'restroom',
            'restrooms', 'credit cards', 'debit cards', 'contactless', 'apple pay', 'google pay',
            'delivery', 'takeout', 'takeaway', 'pickup', 'curbside', 'reservations', 'reservation',
            'appointments', 'appointment', 'dine-in', 'dine in', 'outdoor', 'seating', 'tv',
            'pet-friendly', 'dogs allowed', 'languages', 'breakfast', 'lunch', 'dinner', 'happy hour',
            'gift cards', 'loyalty', 'order online', 'drive-thru', 'drive thru',
        ];

        return in_array($value, $terms, true)
            || collect($terms)->contains(fn (string $term): bool => str_contains($value, $term));
    }

    private function isNavigationLabel(string $name): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $name)));

        $labels = [
            'about', 'about us', 'contact', 'contact us', 'home', 'testimonials', 'reviews', 'gallery',
            'blog', 'schedule an appointment', 'schedule appointment', 'book now', 'book online', 'hours',
            'location', 'directions', 'faq', 'faqs', 'privacy', 'privacy policy', 'terms', 'terms and conditions',
            'menu', 'our menu', 'order online', 'shop', 'careers', 'jobs', 'new patient', 'patient forms',
        ];

        return in_array($value, $labels, true);
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function compactPublicObservation(array $business): array
    {
        return [
            'business_name' => $business['business_name'] ?? null,
            'category' => $business['category'] ?? null,
            'address' => $business['address'] ?? null,
            'rating' => $business['rating'] ?? null,
            'review_count' => $business['review_count'] ?? null,
            'description' => mb_substr((string) ($business['description'] ?? ''), 0, 750),
            'website' => $business['website'] ?? null,
            'phone' => $business['phone'] ?? null,
            'work_hours' => $business['work_hours'] ?? null,
            'services' => array_slice((array) ($business['services'] ?? []), 0, 12),
            'total_photos' => $business['total_photos'] ?? null,
            'category_ids' => array_slice((array) ($business['category_ids'] ?? []), 0, 10),
            'rating_distribution' => $business['rating_distribution'] ?? [],
            'place_topics' => array_slice((array) ($business['place_topics'] ?? []), 0, 20),
            'business_urls' => $business['business_urls'] ?? [],
            'place_id' => $business['place_id'] ?? null,
            'cid' => $business['cid'] ?? null,
            'is_claimed' => $business['is_claimed'] ?? null,
            'observed_at' => $business['observed_at'] ?? null,
            'source' => $business['source'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $competitors
     */
    private function reviewCountComparison(array $business, array $competitors): ?array
    {
        $target = $business['review_count'] ?? null;
        $counts = collect($competitors)->pluck('review_count')->filter(fn ($value): bool => is_int($value))->sort()->values();

        if (! is_int($target) || $counts->isEmpty()) {
            return null;
        }

        $middle = intdiv($counts->count(), 2);
        $median = $counts->count() % 2 === 0
            ? (int) round(($counts[$middle - 1] + $counts[$middle]) / 2)
            : $counts[$middle];

        return [
            'target' => $target,
            'competitor_median' => $median,
            'sample_size' => $counts->count(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $competitors
     */
    private function descriptionComparison(array $competitors): string
    {
        $withDescription = collect($competitors)->filter(fn (array $competitor): bool => filled($competitor['description'] ?? null))->count();

        return $withDescription > 0
            ? $withDescription.' of '.count($competitors).' selected comparators had a description in the sampled data.'
            : 'A description was not present in the selected business or in the sampled comparator data.';
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $competitors
     */
    private function summary(array $business, array $competitors, string $fallback): string
    {
        if ($competitors === []) {
            return 'I reviewed the publicly visible listing for '.$business['business_name'].'. '.$fallback;
        }

        return 'I compared '.$business['business_name'].' with '.count($competitors).' other public business listing(s). '.$fallback;
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $item
     */
    private function sameBusiness(array $business, array $item): bool
    {
        if (filled($business['place_id'] ?? null) && filled($item['place_id'] ?? null)) {
            return hash_equals((string) $business['place_id'], (string) $item['place_id']);
        }
        if (filled($business['cid'] ?? null) && filled($item['cid'] ?? null)) {
            return hash_equals((string) $business['cid'], (string) $item['cid']);
        }

        return $this->normalize((string) ($business['business_name'] ?? '')) === $this->normalize((string) ($item['title'] ?? ''))
            && $this->normalize((string) ($business['address'] ?? '')) === $this->normalize((string) ($item['address'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array{0: float, 1: float}|null
     */
    private function coordinates(array $business): ?array
    {
        $latitude = data_get($business, 'location.latitude');
        $longitude = data_get($business, 'location.longitude');

        return is_numeric($latitude) && is_numeric($longitude)
            ? [(float) $latitude, (float) $longitude]
            : null;
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function locationName(array $business, ProspectReport $report): string
    {
        return (string) ($report->search?->city ?: $this->locationNameFromAddress((string) ($business['address'] ?? $report->address ?? '')));
    }

    private function locationNameFromAddress(?string $address): string
    {
        $segments = array_map('trim', explode(',', (string) $address));

        return $segments[count($segments) >= 2 ? count($segments) - 2 : 0] ?? '';
    }

    private function city(string $address): string
    {
        $segments = array_map([$this, 'normalize'], explode(',', $address));

        return $segments[count($segments) >= 2 ? count($segments) - 2 : 0] ?? '';
    }

    private function displayCity(string $address, string $fallback): string
    {
        $segments = array_values(array_filter(array_map('trim', explode(',', $address))));

        return $segments[count($segments) >= 2 ? count($segments) - 2 : 0] ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $item
     */
    private function comparableCategory(array $business, array $item): bool
    {
        $target = $this->normalize((string) ($business['category'] ?? ''));
        $candidate = $this->normalize((string) ($item['category'] ?? ''));

        if ($target === '' || $candidate === '') {
            return false;
        }

        if ($target === $candidate) {
            return true;
        }

        $targetTokens = array_filter(explode(' ', $target), fn (string $token): bool => mb_strlen($token) > 2);
        $candidateTokens = array_filter(explode(' ', $candidate), fn (string $token): bool => mb_strlen($token) > 2);

        return array_intersect($targetTokens, $candidateTokens) !== [];
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? ''));
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenProviderItems(array $items, int $depth = 0): array
    {
        $flattened = [];

        foreach ($items as $item) {
            // Paid placements are not search positions or competitors.
            if (! is_array($item) || ($item['type'] ?? null) === 'maps_paid_item') {
                continue;
            }

            if (filled($item['title'] ?? null)) {
                $flattened[] = $item;

                continue;
            }

            if ($depth < 3) {
                $nested = is_array($item['items'] ?? null)
                    ? (array) $item['items']
                    : (array_is_list($item) ? $item : []);
                $flattened = [...$flattened, ...$this->flattenProviderItems($nested, $depth + 1)];
            }
        }

        return $flattened;
    }

    /**
     * Review and post observations: wrapper results are unwrapped and their
     * nested elements returned as the observations.
     *
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenActivityItems(array $items, int $depth = 0): array
    {
        $flattened = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            // A provider result wrapper carries the listing title and a nested
            // items list; the nested elements are the observations, never the wrapper.
            $nested = is_array($item['items'] ?? null) && $item['items'] !== []
                ? (array) $item['items']
                : (array_is_list($item) ? $item : null);

            if ($nested !== null) {
                if ($depth < 3) {
                    $flattened = [...$flattened, ...$this->flattenActivityItems($nested, $depth + 1)];
                }

                continue;
            }

            $flattened[] = $item;
        }

        return $flattened;
    }
}
