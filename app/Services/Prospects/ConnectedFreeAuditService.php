<?php

namespace App\Services\Prospects;

use App\Jobs\BuildConnectedFreeAuditJob;
use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\FreeAuditConnection;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileAnalysisContext;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ConnectedFreeAuditService
{
    public function __construct(
        private readonly GoogleProfileReadService $profiles,
        private readonly ComprehensiveProfileAuditService $comprehensiveAudit,
        private readonly ProfileAnalysisEngine $analysisEngine,
        private readonly BusinessActionRegistry $actions,
        private readonly FreeAuditConnectionService $connections,
        private readonly ProspectReportService $prospectReports,
        private readonly BusinessUnderstandingService $businessUnderstanding,
    ) {}

    public function build(FreeAuditConnection $connection): ProspectReport
    {
        $report = $this->queue($connection, (string) $connection->selected_channel_id, fresh: true, dispatch: false);

        return $this->buildReport($report);
    }

    /**
     * Create an immutable queued report for one intentional audit run. An
     * accidental duplicate while a run is already in progress returns that
     * in-progress report; an explicit fresh run always creates a new report.
     */
    public function queue(
        FreeAuditConnection $connection,
        string $channelId,
        bool $fresh = false,
        bool $dispatch = true,
    ): ProspectReport {
        if (! $fresh && $this->connections->hasInProgressReport($connection)) {
            return $connection->reports()
                ->whereIn('status', ['queued', 'running'])
                ->latest('id')
                ->firstOrFail();
        }

        $channel = $this->connections->selectChannel($connection, $channelId);

        $report = ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => null,
            'listing_key' => 'connected:'.Str::uuid(),
            'anonymous_session_hash' => null,
            'business_name' => (string) ($channel['name'] ?? 'Google Business Profile'),
            'address' => $channel['address'] ?? null,
            'category' => null,
            'identity_verification' => null,
            'audit_mode' => 'connected',
            'connection_id' => $connection->getKey(),
            'status' => 'queued',
            'source_metadata' => [
                'channel_id' => (string) $channel['id'],
                'channel_name' => (string) ($channel['name'] ?? ''),
                'channel_address' => $channel['address'] ?? null,
                'authorization_mode' => $this->internalValidationAuthorized() ? 'internal_validation' : 'public',
            ],
            'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(app(ProspectSettingsService::class)->reportTtlDays()),
            'analysis_status' => 'pending',
            'progress' => $this->initialProgress(),
            'cost_basis' => 'estimated',
        ]);

        if ($dispatch) {
            BuildConnectedFreeAuditJob::dispatch($report->getKey())->onQueue('ai');
        }

        return $report;
    }

    public function buildReport(ProspectReport $report): ProspectReport
    {
        $connection = $report->connection;

        if ($connection === null || $report->audit_mode !== 'connected') {
            throw new ProspectIntelligenceException('connection_not_ready', 'This report is not a connected audit.');
        }

        $lock = Cache::lock('connected-free-audit:report:'.$report->getKey(), 300);

        if (! $lock->get()) {
            throw new ProspectIntelligenceException('analysis_in_progress', 'This connected audit is already being generated.');
        }

        try {
            $report->refresh();

            if (in_array($report->status, ['completed', 'completed_partial', 'failed', 'revoked'], true)) {
                return $report;
            }

            $report->forceFill(['status' => 'running', 'analysis_status' => 'running'])->save();
            $metadata = (array) ($report->source_metadata ?? []);
            $channelId = (string) ($metadata['channel_id'] ?? $connection->selected_channel_id ?? '');

            if ($channelId === '') {
                throw new ProspectIntelligenceException('connection_not_ready', 'Select a Google location to continue.');
            }

            $this->setProgress($report, 'collecting_authorized_profile');
            $channel = [
                'id' => $channelId,
                'name' => (string) ($metadata['channel_name'] ?? $connection->selected_channel_name ?? 'Google Business Profile'),
                'address' => $metadata['channel_address'] ?? $connection->selected_channel_address,
            ];
            $snapshot = $this->profiles->transientSnapshot((string) $connection->team_id, $channel);

            if ($snapshot->status === 'failed') {
                return $this->persistFailed($report, $connection, $channel, $snapshot);
            }

            $this->setProgress($report, 'identifying_public_listing', complete: ['collecting_authorized_profile']);
            $research = $this->prospectReports->researchConnected(
                $this->publicIdentity($snapshot, $channel),
                'connected-audit:'.$report->uuid,
                internalValidation: (string) data_get($report->source_metadata, 'authorization_mode', 'public') === 'internal_validation',
            );
            $publicObservation = is_array($research['business'] ?? null) ? $research['business'] : null;
            $this->setProgress(
                $report,
                'researching_website',
                complete: $publicObservation === null
                    ? []
                    : ['identifying_public_listing', 'collecting_dataforseo', 'researching_keywords_competitors', 'analyzing_visibility'],
                skip: $publicObservation === null
                    ? ['identifying_public_listing', 'collecting_dataforseo', 'researching_keywords_competitors', 'analyzing_visibility']
                    : [],
            );
            $publicSnapshot = $publicObservation === null ? null : new ProfileSnapshot([
                'uuid' => (string) Str::uuid(),
                'provider' => 'dataforseo',
                'status' => 'completed',
                'identity_match_status' => 'matched',
                'normalized' => $publicObservation,
                'capability_matrix' => (array) ($publicObservation['capability_matrix'] ?? ['public_observation' => 'available']),
                'provider_metadata' => [
                    'place_id' => $publicObservation['place_id'] ?? null,
                    'cid' => $publicObservation['cid'] ?? null,
                    'observed_at' => $publicObservation['observed_at'] ?? now()->toIso8601String(),
                ],
                'content_hash' => hash('sha256', json_encode($publicObservation, JSON_THROW_ON_ERROR)),
                'captured_at' => now(),
                'expires_at' => now()->addDay(),
                'cost_usd' => (float) ($research['cost_usd'] ?? 0),
                'cost_basis' => 'provider_reported_or_worst_case',
            ]);
            $facts = $publicObservation === null ? [] : [[
                'key' => 'public_listing',
                'value' => $publicObservation,
                'source_type' => 'dataforseo',
                'source_reference' => 'google_my_business_info_live',
                'verification_status' => 'observed',
                'observed_at' => $publicObservation['observed_at'] ?? now()->toIso8601String(),
            ]];
            $comprehensive = $this->comprehensiveAudit->connected($snapshot, [], $publicSnapshot);
            $deterministic = $this->reportOpportunities($comprehensive);
            $this->setProgress($report, 'ai_understanding', complete: ['researching_website']);
            $synthesis = $this->synthesize($connection, $snapshot, $comprehensive, $deterministic, $research, $facts);
            $this->setProgress(
                $report,
                'preparing_improvements',
                complete: ($synthesis['mode'] ?? null) === 'completed_with_ai' ? ['ai_understanding'] : [],
                skip: ($synthesis['mode'] ?? null) === 'completed_with_ai' ? [] : ['ai_understanding'],
            );
            $this->setProgress($report, 'generating_report', complete: ['preparing_improvements']);
            $built = $this->persistCompleted($report, $connection, $channel, $snapshot, $comprehensive, $deterministic, $synthesis, $research, $publicObservation);
            $this->setProgress($report, null, complete: ['generating_report']);
            $this->connections->markCompleted($connection);
            $readiness = app(ProfileReadinessScore::class)->compute($built);
            $built->forceFill([
                'readiness_score' => $readiness['score'],
                'readiness_score_methodology' => $readiness['methodology_version'],
            ])->save();
            $built = $this->prospectReports->refreshGrowthOpportunities(
                $built,
                null,
                null,
                (string) $connection->team_id,
            );

            return $built->refresh();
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
            $this->connections->markError($connection, $exception->getMessage());
            Log::warning('Connected free audit failed.', [
                'connection_uuid' => $connection->uuid,
                'report_uuid' => $report->uuid,
                'category' => $category,
            ]);

            throw $exception;
        } finally {
            $lock->release();
        }
    }

    /**
     * Recompute deterministic connected-audit findings from an already-read
     * profile snapshot without a new provider read. This is used to repair
     * existing reports after deterministic audit rules are corrected.
     *
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $publicObservation
     * @param  array<string, mixed>  $comprehensive
     * @return array{opportunities: array<int, array<string, mixed>>, business_understanding: array<string, mixed>, summary: string}
     */
    public function recomputeDeterministic(array $normalized, ?array $publicObservation, array $comprehensive): array
    {
        $opportunities = $this->reportOpportunities($comprehensive);
        $snapshot = new ProfileSnapshot([
            'normalized' => $normalized,
            'status' => 'completed',
        ]);

        return [
            'opportunities' => $opportunities,
            'business_understanding' => $this->businessUnderstanding(
                null,
                $normalized,
                $publicObservation,
                $comprehensive,
            ),
            'summary' => $this->deterministicSummary($snapshot, $opportunities),
        ];
    }

    /**
     * @param  array<string, mixed>  $comprehensive
     * @return array<int, array<string, mixed>>
     */
    private function reportOpportunities(array $comprehensive): array
    {
        $items = array_merge(
            (array) ($comprehensive['opportunities'] ?? []),
            (array) ($comprehensive['service_opportunities'] ?? []),
            (array) ($comprehensive['attribute_opportunities'] ?? []),
        );

        return collect($items)
            ->filter(fn (mixed $item): bool => is_array($item) && filled($item['title'] ?? $item['field'] ?? null))
            ->map(fn (array $item): array => $this->toReportOpportunity($item))
            ->take(12)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $comprehensive
     * @param  array<int, array<string, mixed>>  $deterministic
     * @return array<string, mixed>
     */
    private function synthesize(
        FreeAuditConnection $connection,
        ProfileSnapshot $snapshot,
        array $comprehensive,
        array $deterministic,
        array $research,
        array $facts,
    ): array {
        $publicObservation = is_array($research['business'] ?? null) ? $research['business'] : null;
        $fallback = [
            'mode' => 'deterministic',
            'summary' => $this->deterministicSummary($snapshot, $deterministic),
            'strengths' => $this->strengths($snapshot, $comprehensive),
            'opportunities' => $deterministic,
            'limitations' => (array) ($comprehensive['limitations'] ?? []),
            'prompt_id' => null,
            'prompt_version' => null,
            'knowledge_id' => null,
            'knowledge_version' => null,
            'execution_id' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'ai_cost' => null,
        ];
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();
        $prompt = $feature ? app(PromptRegistryService::class)->activeFor($feature, 'profile_optimization_audit') : null;

        if (! $feature instanceof AiBrainFeature || $prompt === null) {
            return $fallback;
        }

        $knowledge = $feature->activeKnowledgeVersion();
        $context = new ProfileAnalysisContext(
            mode: ProfileAnalysisContext::CONNECTED,
            businessName: (string) data_get($snapshot->normalized, 'business_name'),
            authorizedProfile: $this->authorizedProfileForAi($snapshot),
            publicObservation: $publicObservation === null ? null : $this->compactPublicObservation($publicObservation),
            facts: $facts,
            capabilityMatrix: (array) $snapshot->capability_matrix,
            actionRegistry: $this->registeredActions(),
            approvedKnowledge: $knowledge?->content ?? [],
            operation: 'connected_free_audit',
            promptKey: 'profile_optimization_audit',
            projectedInputTokens: (int) config('services.profile_optimization.audit_projected_input_tokens', 7000),
            maxOutputTokens: (int) config('services.profile_optimization.audit_max_output_tokens', 4000),
            operationCostCap: (float) config('services.profile_optimization.audit_cost_limit_usd', 0.10),
            allowedFields: ProfileAnalysisContext::connectedAllowedFields(),
            sourceEvidenceKeys: ProfileAnalysisContext::connectedEvidenceKeys(),
            comprehensiveAudit: $this->comprehensiveAudit->promptPayload($comprehensive),
            previousDecisions: [],
        );

        try {
            $analysis = $this->analysisEngine->analyze($feature, $prompt, $knowledge, $context);
            $output = $analysis->output;
            $aiOpportunities = collect((array) ($output['findings'] ?? []))
                ->filter(fn (array $finding): bool => ! in_array($finding['status'] ?? null, ['already_optimized', 'no_action_required', 'unsupported'], true))
                ->map(fn (array $finding): array => $this->toReportOpportunity($finding))
                ->values()
                ->all();
            $merged = $this->mergeOpportunities($deterministic, $aiOpportunities);
            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $feature->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $knowledge?->getKey(),
                'ai_cost_reservation_id' => $analysis->reservation->getKey(),
                'operation' => 'connected_free_audit',
                'provider' => $analysis->providerResult->provider,
                'model' => $analysis->providerResult->model,
                'status' => 'success',
                'input_summary' => ['connection_uuid' => $connection->uuid],
                'output_summary' => [
                    'finding_count' => count($aiOpportunities),
                    'summary' => mb_substr((string) $output['summary'], 0, 1000),
                ],
                'input_tokens' => $analysis->providerResult->inputTokens,
                'output_tokens' => $analysis->providerResult->outputTokens,
                'estimated_cost' => $analysis->providerResult->estimatedCost,
                'cost_basis' => $analysis->reservation->cost_basis,
                'retention_expires_at' => now()->addDay(),
            ]);

            return [
                'mode' => 'completed_with_ai',
                'summary' => (string) $output['summary'],
                'strengths' => $this->strengths($snapshot, $comprehensive, (array) ($output['findings'] ?? [])),
                'opportunities' => $merged,
                'limitations' => array_slice(array_values(array_map('strval', (array) ($output['limitations'] ?? []))), 0, 8),
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'knowledge_id' => $knowledge?->getKey(),
                'knowledge_version' => $knowledge?->version,
                'execution_id' => $execution->getKey(),
                'input_tokens' => $analysis->providerResult->inputTokens,
                'output_tokens' => $analysis->providerResult->outputTokens,
                'ai_cost' => $analysis->providerResult->estimatedCost,
            ];
        } catch (Throwable $exception) {
            Log::info('Connected free audit used deterministic fallback.', [
                'connection_uuid' => $connection->uuid,
                'category' => $exception instanceof AiBrainException ? $exception->category : 'ai_unavailable',
                'error_class' => get_class($exception),
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return $fallback;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $deterministic
     * @param  array<int, array<string, mixed>>  $aiOpportunities
     * @return array<int, array<string, mixed>>
     */
    private function mergeOpportunities(array $deterministic, array $aiOpportunities): array
    {
        $merged = collect($deterministic);

        foreach ($aiOpportunities as $opportunity) {
            $duplicate = $merged->contains(
                fn (array $existing): bool => ($existing['field'] ?? null) === ($opportunity['field'] ?? null)
                    && ($existing['action_key'] ?? null) === ($opportunity['action_key'] ?? null),
            );

            if (! $duplicate) {
                $merged->push($opportunity);
            }
        }

        return $merged->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function toReportOpportunity(array $item): array
    {
        $field = (string) ($item['field'] ?? 'profile');
        $title = (string) ($item['title'] ?? $this->fieldLabel($field));
        $current = $this->displayValue($item['current_value'] ?? null);
        $proposed = $this->displayProposed($item['proposed_value'] ?? null);
        $status = (string) ($item['status'] ?? 'improvement_identified');

        return [
            'title' => $title,
            'observed' => $current,
            'comparison' => $this->comparisonText($status, $current, $proposed),
            'why_it_matters' => (string) ($item['why_it_matters'] ?? ''),
            'improvement' => $proposed,
            'greplio_can_help' => $this->helpText($item['action_key'] ?? null),
            'confidence' => $item['confidence'] ?? null,
            'impact_category' => $item['impact_category'] ?? null,
            'requires_confirmation' => (bool) ($item['requires_customer_input'] ?? false),
            'field' => $field,
            'action_key' => $item['action_key'] ?? null,
            'source' => 'authorized_google',
        ];
    }

    private function displayValue(mixed $value): string
    {
        if ($value === null || $value === '' || (is_array($value) && $value === [])) {
            return 'Not currently set';
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            if (is_string($value['text'] ?? null)) {
                return (string) $value['text'];
            }

            return mb_substr(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 600);
        }

        return (string) $value;
    }

    private function displayProposed(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Confirmation needed before any change is prepared.';
        }

        if (is_array($value) && isset($value['services'])) {
            return collect((array) $value['services'])->map(fn (mixed $service): string => is_array($service)
                ? (string) ($service['name'] ?? $service['title'] ?? '')
                : (string) $service)->filter()->implode(', ');
        }

        if (is_array($value) && is_string($value['text'] ?? null)) {
            return (string) $value['text'];
        }

        return $this->displayValue($value);
    }

    private function comparisonText(string $status, string $current, string $proposed): string
    {
        return match ($status) {
            'already_optimized', 'no_action_required' => 'Already appropriate.',
            'improvement_identified' => $proposed === 'Confirmation needed before any change is prepared.'
                ? 'A concrete improvement is prepared in the next step.'
                : 'Proposed: '.$proposed,
            default => 'Current: '.$current.'. Next: confirmation.',
        };
    }

    private function helpText(?string $actionKey): string
    {
        return match ($actionKey) {
            'confirm_business_description' => 'I can prepare an exact, factual description for your approval.',
            'confirm_services' => 'I can prepare individual services with specific descriptions for your approval.',
            'confirm_attribute' => 'I can prepare the exact attribute value once you confirm it.',
            'confirm_opening_hours' => 'I can prepare exact opening hours once you confirm them.',
            'confirm_primary_category' => 'I can verify and prepare the correct primary category.',
            'confirm_primary_phone' => 'I can prepare the exact public phone number once confirmed.',
            'confirm_website' => 'I can prepare the exact website once confirmed.',
            'upload_business_photo' => 'I can send you a secure link to upload an authentic photo.',
            default => 'After you activate, I can prepare and execute this with your explicit approval.',
        };
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'business_description' => 'Business description',
            'primary_category' => 'Primary category',
            'service_list' => 'Services',
            'attributes' => 'Attributes',
            'regular_hours' => 'Opening hours',
            'primary_phone' => 'Primary phone',
            'website' => 'Website',
            'media' => 'Photographs',
            default => str($field)->replace('_', ' ')->title()->toString(),
        };
    }

    /**
     * @param  array<string, mixed>  $comprehensive
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<int, string>
     */
    private function strengths(ProfileSnapshot $snapshot, array $comprehensive, array $findings = []): array
    {
        $normalized = (array) $snapshot->normalized;
        $strengths = [];
        $observed = [
            'Primary category' => data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name')),
            'Website' => data_get($normalized, 'website'),
            'Phone' => data_get($normalized, 'primary_phone'),
            'Regular hours' => data_get($normalized, 'regular_hours.periods'),
            'Description' => data_get($normalized, 'description'),
        ];

        foreach ($observed as $label => $value) {
            if (! in_array($value, [null, '', []], true)) {
                $strengths[] = $label.' is set on your Google profile.';
            }
        }

        foreach ($findings as $finding) {
            if (($finding['status'] ?? null) === 'already_optimized' && filled($finding['field'] ?? null)) {
                $strengths[] = $this->fieldLabel((string) $finding['field']).' is already appropriate.';
            }
        }

        $strengths = array_values(array_unique($strengths));

        return $strengths === []
            ? ['I connected to your authorized Google Business Profile and completed a read-only review.']
            : array_slice($strengths, 0, 6);
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     */
    private function deterministicSummary(ProfileSnapshot $snapshot, array $opportunities): string
    {
        $name = (string) data_get($snapshot->normalized, 'business_name', 'your business');

        if ($opportunities === []) {
            return "I reviewed the authorized Google Business Profile for {$name}. The profile fields I could verify are already in good shape, and I won't invent problems just to create a sales opportunity.";
        }

        return "I reviewed the authorized Google Business Profile for {$name} and found ".count($opportunities).' evidence-backed opportunity(ies) worth your attention.';
    }

    /**
     * The shared business understanding for connected audits: AI on top of the
     * deterministic fallback, enriched with the public research already
     * computed. It only claims what the authorized profile, public observation
     * or collected evidence actually supports.
     *
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $publicObservation
     * @param  array<string, mixed>  $comprehensive
     * @param  array<string, mixed>|null  $research
     * @return array<string, mixed>
     */
    private function businessUnderstanding(
        ?ProspectReport $report,
        array $normalized,
        ?array $publicObservation,
        array $comprehensive,
        ?array $research = null,
    ): array {
        $listing = $this->connectedListing($normalized, $publicObservation);
        $gaps = $this->connectedUnderstandingGaps($normalized, (array) data_get($comprehensive, 'website_evidence', []));
        $fallback = $this->businessUnderstanding->deterministic(
            $listing,
            'connected',
            $gaps,
            $this->deterministicUnderstandingSummary(
                (string) $listing['business_name'],
                (string) $listing['category'],
                (string) $listing['address'],
                $listing['services'],
                (string) ($listing['description'] ?? ''),
                $gaps,
            ),
        );

        if ($report === null) {
            return $fallback;
        }

        $promptAudit = $this->comprehensiveAudit->promptPayload($comprehensive);

        return $this->businessUnderstanding->analyze(
            $report,
            'connected',
            $listing,
            $promptAudit['website_evidence'] ?? [],
            Arr::only($promptAudit, ['registry_version', 'coverage_summary', 'coverage_ledger', 'limitations']),
            $this->connectedEnrichment($normalized, $research),
            false,
            $fallback,
        );
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function connectedListing(array $normalized, ?array $publicObservation): array
    {
        $address = data_get($normalized, 'address');
        $regionCode = is_array($address) ? (string) data_get($address, 'regionCode', '') : '';
        $languageCode = is_array($address) ? (string) data_get($address, 'languageCode', '') : '';
        $serviceItems = (array) data_get($normalized, 'service_items', []);
        $serviceTypes = (array) data_get($normalized, 'primary_category.serviceTypes', []);
        $serviceNames = array_values(array_filter(array_map(
            fn (mixed $service): string => is_array($service) ? (string) ($service['name'] ?? $service['displayName'] ?? '') : (string) $service,
            $serviceItems,
        ), fn (string $service): bool => trim($service) !== ''));

        if ($serviceNames === []) {
            $serviceNames = array_values(array_filter(array_map(
                fn (mixed $service): string => is_array($service) ? (string) ($service['displayName'] ?? '') : (string) $service,
                $serviceTypes,
            ), fn (string $service): bool => trim($service) !== ''));
        }

        return [
            'business_name' => data_get($normalized, 'business_name', 'this business'),
            'category' => data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name', '')) ?: ($publicObservation['category'] ?? null),
            'address' => $this->displayAddress($normalized, ['id' => '', 'name' => (string) data_get($normalized, 'business_name', ''), 'address' => null]),
            'services' => array_values(array_unique($serviceNames)),
            'description' => trim((string) data_get($normalized, 'description', '')),
            'website' => data_get($normalized, 'website'),
            'phone' => data_get($normalized, 'primary_phone'),
            'work_hours' => data_get($normalized, 'regular_hours'),
            'language_country' => $this->languageCountry($regionCode, $languageCode),
            'source' => 'authorized_google',
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>  $websiteEvidence
     * @return array<int, array{kind: string, detail: string}>
     */
    private function connectedUnderstandingGaps(array $normalized, array $websiteEvidence): array
    {
        $gaps = [];
        $description = trim((string) data_get($normalized, 'description', ''));
        $website = (string) data_get($normalized, 'website', '');
        $serviceNames = (array) data_get($this->connectedListing($normalized, null), 'services', []);
        $mediaCount = (int) data_get($normalized, 'media_count', 0);

        if ($description === '') {
            $gaps[] = ['kind' => 'missing', 'detail' => 'The authorized Google profile does not currently have a business description.'];
        }

        if ($serviceNames === []) {
            $gaps[] = ['kind' => 'missing', 'detail' => 'The authorized Google profile does not list structured services.'];
        }

        if ($mediaCount === 0) {
            $gaps[] = ['kind' => 'missing', 'detail' => 'The authorized Google profile has no photos.'];
        }

        $websiteText = trim(implode(' ', array_map(
            fn (array $page): string => trim((string) ($page['text'] ?? '')),
            (array) ($websiteEvidence['pages'] ?? []),
        )));

        if ($websiteText === '' || preg_match('/hosting|cpanel|a future space|placeholder|coming soon|under construction/i', $websiteText) === 1) {
            $gaps[] = [
                'kind' => 'contradictory',
                'detail' => 'The website at '.($website !== '' ? $website : 'the profile URL').' did not provide usable business information, so it could not be used as evidence of the actual services.',
            ];
        }

        return $gaps;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $research
     * @return array<string, mixed>
     */
    private function connectedEnrichment(array $normalized, ?array $research): array
    {
        return $this->businessUnderstanding->enrichment(
            $normalized,
            $research['comparison'] ?? null,
            $research['visibility'] ?? null,
            $research['search_demand'] ?? null,
        );
    }

    private function languageCountry(string $regionCode, string $languageCode): ?string
    {
        if ($regionCode === '' && $languageCode === '') {
            return null;
        }

        if ($regionCode !== '' && $languageCode !== '') {
            return strtoupper($languageCode).'; '.strtoupper($regionCode);
        }

        return strtoupper($regionCode !== '' ? $regionCode : $languageCode);
    }

    /**
     * @param  array<int, string>  $serviceNames
     * @param  array<int, array{kind: string, detail: string}>  $gaps
     */
    private function deterministicUnderstandingSummary(
        string $name,
        string $category,
        string $location,
        array $serviceNames,
        string $description,
        array $gaps,
    ): string {
        $categoryPhrase = $category !== '' ? 'a '.$category : 'a business';
        $locationPhrase = $location !== '' ? ' in '.$location : '';
        $opening = "{$name} is {$categoryPhrase}{$locationPhrase}.";
        $offerings = $serviceNames === []
            ? 'The authorized profile does not yet list structured services.'
            : 'The authorized profile indicates '.implode(', ', $serviceNames).'.';
        $missing = $gaps === []
            ? 'No material information gaps were identified from the available profile data.'
            : 'Key gaps include: '.implode('; ', array_map(fn (array $gap): string => $gap['detail'], $gaps)).'.';

        return trim($opening.' '.$offerings.' '.$missing);
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizedProfileForAi(ProfileSnapshot $snapshot): array
    {
        $availableAttributes = collect((array) data_get($snapshot->normalized, 'available_attributes', []));

        return [
            'business_name' => data_get($snapshot->normalized, 'business_name'),
            'description' => data_get($snapshot->normalized, 'description'),
            'website' => data_get($snapshot->normalized, 'website'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            'address' => data_get($snapshot->normalized, 'address'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'secondary_categories' => data_get($snapshot->normalized, 'secondary_categories'),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours'),
            'special_hours' => data_get($snapshot->normalized, 'special_hours'),
            'service_items' => data_get($snapshot->normalized, 'service_items'),
            'media_count' => data_get($snapshot->normalized, 'media_count'),
            'media_categories' => collect((array) data_get($snapshot->normalized, 'media_items', []))
                ->pluck('locationAssociation.category')
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'food_menu_count' => count((array) data_get($snapshot->normalized, 'food_menus', [])),
            'current_attributes' => data_get($snapshot->normalized, 'current_attributes'),
            'available_attribute_count' => $availableAttributes->count(),
            'available_attribute_groups' => $availableAttributes->pluck('groupDisplayName')->filter()->unique()->values()->all(),
            'available_attribute_names' => $availableAttributes->pluck('parent')->filter()->values()->all(),
            'category_validation' => data_get($snapshot->normalized, 'category_validation'),
            'search_keyword_sample' => collect((array) data_get($snapshot->normalized, 'search_keywords', []))->take(20)->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function registeredActions(): array
    {
        return collect($this->actions->all())
            ->filter(fn (array $definition): bool => in_array($definition['allowed_operation'] ?? null, ['profile_update', 'request_information'], true))
            ->all();
    }

    /**
     * Connected public research may use the internal-validation budget only
     * when that benchmark is explicitly enabled server-side. Production relies
     * on the normal public prospect spending authorization instead.
     */
    private function internalValidationAuthorized(): bool
    {
        return (bool) config('profile_audit.internal_benchmark.enabled', false);
    }

    /**
     * Ordered, persisted execution stages for the connected audit. Stages are
     * honest boundaries of the real pipeline; unavailable stages are marked
     * skipped rather than given a fake percentage.
     *
     * @return array<string, string>
     */
    private function stages(): array
    {
        return [
            'queued' => 'Audit queued',
            'collecting_authorized_profile' => 'Collecting authorized Google profile data',
            'identifying_public_listing' => 'Identifying the public listing',
            'collecting_dataforseo' => 'Collecting DataForSEO business information',
            'researching_website' => 'Researching the website and business offerings',
            'researching_keywords_competitors' => 'Researching keywords and competitors',
            'analyzing_visibility' => 'Analyzing local Maps visibility',
            'ai_understanding' => 'AI business understanding',
            'preparing_improvements' => 'Preparing profile improvements',
            'generating_report' => 'Generating the final report',
        ];
    }

    /**
     * @return array{current: string, updated_at: string, stages: array<int, array{key: string, label: string, status: string}>}
     */
    private function initialProgress(): array
    {
        return $this->progressSnapshot(null, complete: ['queued']);
    }

    /**
     * @param  array<int, string>  $complete
     * @param  array<int, string>  $skip
     */
    private function setProgress(ProspectReport $report, ?string $current, array $complete = [], array $skip = []): void
    {
        $report->forceFill([
            'progress' => $this->progressSnapshot($current, $complete, $skip, $report->progress),
        ])->save();
    }

    /**
     * @param  array<int, string>  $complete
     * @param  array<int, string>  $skip
     * @return array{current: ?string, updated_at: string, stages: array<int, array{key: string, label: string, status: string}>}
     */
    private function progressSnapshot(?string $current, array $complete = [], array $skip = [], mixed $previous = null): array
    {
        $definitions = $this->stages();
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
     * @param  array{id: string, name: string, address: ?string}  $channel
     * @param  array<string, mixed>  $comprehensive
     * @param  array<int, array<string, mixed>>  $deterministic
     * @param  array<string, mixed>  $synthesis
     * @param  array<string, mixed>  $research
     * @param  array<string, mixed>|null  $publicObservation
     */
    private function persistCompleted(
        ProspectReport $report,
        FreeAuditConnection $connection,
        array $channel,
        ProfileSnapshot $snapshot,
        array $comprehensive,
        array $deterministic,
        array $synthesis,
        array $research,
        ?array $publicObservation,
    ): ProspectReport {
        $normalized = (array) $snapshot->normalized;
        $providerCost = (float) ($research['cost_usd'] ?? 0);

        $report->forceFill([
            'place_id' => data_get($snapshot->provider_metadata, 'place_id') ?: ($publicObservation['place_id'] ?? null),
            'cid' => $publicObservation['cid'] ?? null,
            'business_name' => (string) data_get($normalized, 'business_name', $channel['name']),
            'address' => $this->displayAddress($normalized, $channel),
            'category' => (string) data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name', '')),
            'identity_verification' => $publicObservation === null ? 'authorized_google' : 'authorized_google_plus_public_match',
            'status' => 'completed',
            'business_snapshot' => $this->businessSnapshot($normalized, $publicObservation),
            'profile_snapshot' => $normalized,
            'source_comparison' => $this->sourceComparison($snapshot, $publicObservation),
            'business_data' => $this->businessData($snapshot, $publicObservation),
            'registry_version' => $comprehensive['registry_version'] ?? null,
            'coverage_summary' => $comprehensive['coverage_summary'] ?? [],
            'section_analysis' => $comprehensive['section_analysis'] ?? [],
            'evidence_graph' => $comprehensive['evidence_graph'] ?? [],
            'website_evidence' => $comprehensive['website_evidence'] ?? [],
            'competitor_comparison' => (array) ($research['comparison'] ?? []),
            'competitor_intelligence' => (array) ($research['competitor_intelligence'] ?? []),
            'search_visibility' => (array) ($research['visibility'] ?? []),
            'local_visibility' => (array) ($research['local_visibility'] ?? []),
            'google_search_keywords' => (array) data_get($normalized, 'search_keywords', []),
            'search_demand' => (array) ($research['search_demand'] ?? []),
            'search_intelligence' => (array) ($research['search_intelligence'] ?? []),
            'prepared_work' => app(PreparedWorkService::class)->build($normalized, $publicObservation, $comprehensive, [
                'country' => (string) data_get($research, 'search_demand.country', 'United States'),
                'language' => (string) data_get($research, 'search_demand.language', 'en'),
                'keywords' => collect((array) data_get($research, 'search_demand.acquisition_keywords', []))->pluck('keyword')->filter()->values()->all(),
            ]),
            'management_plan' => app(ManagementPlanService::class)->buildIntelligent(
                $this->businessSnapshot($normalized, $publicObservation),
                (array) ($research['comparison'] ?? []),
                (array) ($research['visibility'] ?? []),
                (array) $synthesis['opportunities'],
                ['language' => (string) data_get($research, 'search_demand.language', 'en')],
            ),
            'strengths' => $synthesis['strengths'],
            'opportunities' => $synthesis['opportunities'],
            'summary' => (string) $synthesis['summary'],
            'business_understanding' => $this->businessUnderstanding(
                $report,
                $normalized,
                $publicObservation,
                $comprehensive,
                $research,
            ),
            'limitations' => array_values(array_unique([
                ...(array) $synthesis['limitations'],
                ...(array) ($research['limitations'] ?? []),
            ])),
            'source_metadata' => [
                'provider' => 'bundle_social',
                'observed_at' => now()->toIso8601String(),
                'capability_matrix' => (array) $snapshot->capability_matrix,
                'provider_metadata' => (array) $snapshot->provider_metadata,
                'connection_uuid' => $connection->uuid,
                'audit_mode' => 'connected',
                'public_research' => [
                    'identity' => $research['identity'] ?? 'not_resolved',
                    'queries' => (array) ($research['queries'] ?? []),
                    'competitor_count' => count((array) ($research['competitors'] ?? [])),
                    'provider' => 'dataforseo',
                ],
            ],
            'public_token_encrypted' => null,
            'observed_at' => now(),
            'expires_at' => now()->addDays(app(ProspectSettingsService::class)->reportTtlDays()),
            'analysis_status' => $synthesis['mode'],
            'ai_brain_prompt_id' => $synthesis['prompt_id'],
            'prompt_version' => $synthesis['prompt_version'],
            'ai_knowledge_version_id' => $synthesis['knowledge_id'],
            'knowledge_version' => $synthesis['knowledge_version'],
            'ai_execution_id' => $synthesis['execution_id'],
            'input_tokens' => $synthesis['input_tokens'],
            'output_tokens' => $synthesis['output_tokens'],
            'estimated_ai_cost_usd' => $synthesis['ai_cost'],
            'actual_provider_cost_usd' => $providerCost,
            'cost_basis' => $providerCost > 0 ? 'provider_reported_or_worst_case' : 'not_charged',
            'retention_expires_at' => now()->addDays(app(ProspectSettingsService::class)->retentionDays()),
        ])->save();

        return $report->refresh();
    }

    /**
     * @param  array{id: string, name: string, address: ?string}  $channel
     */
    private function persistFailed(
        ProspectReport $report,
        FreeAuditConnection $connection,
        array $channel,
        ProfileSnapshot $snapshot,
    ): ProspectReport {
        $report->forceFill([
            'business_name' => $channel['name'],
            'address' => $channel['address'],
            'category' => null,
            'identity_verification' => 'authorized_google',
            'status' => 'failed',
            'business_snapshot' => [],
            'profile_snapshot' => (array) $snapshot->normalized,
            'source_comparison' => [],
            'business_data' => [],
            'coverage_summary' => [],
            'section_analysis' => [],
            'evidence_graph' => [],
            'website_evidence' => [],
            'competitor_comparison' => [],
            'search_visibility' => [],
            'google_search_keywords' => [],
            'search_demand' => [],
            'management_plan' => [],
            'strengths' => [],
            'opportunities' => [],
            'summary' => 'The authorized Google profile could not be read.',
            'limitations' => [$snapshot->error_message ?: 'The provider did not return a readable profile.'],
            'source_metadata' => ['provider' => 'bundle_social', 'connection_uuid' => $connection->uuid],
            'public_token_encrypted' => null,
            'observed_at' => now(),
            'expires_at' => now()->addDay(),
            'analysis_status' => 'failed',
            'error_code' => $snapshot->error_code ?: 'profile_read_failed',
            'error_message' => $snapshot->error_message,
            'retention_expires_at' => now()->addDay(),
        ])->save();

        return $report->refresh();
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function businessSnapshot(array $normalized, ?array $publicObservation): array
    {
        return [
            'business_name' => data_get($normalized, 'business_name'),
            'address' => data_get($normalized, 'address'),
            'category' => data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name')),
            'description' => data_get($normalized, 'description'),
            'website' => data_get($normalized, 'website'),
            'phone' => data_get($normalized, 'primary_phone'),
            'work_hours' => data_get($normalized, 'regular_hours'),
            'services' => data_get($normalized, 'service_items'),
            'total_photos' => data_get($normalized, 'media_count'),
            'rating' => data_get($normalized, 'rating', $publicObservation['rating'] ?? null),
            'review_count' => data_get($normalized, 'review_count', $publicObservation['review_count'] ?? null),
            'public_rating' => $publicObservation['rating'] ?? null,
            'public_review_count' => $publicObservation['review_count'] ?? null,
            'public_description' => $publicObservation['description'] ?? null,
            'public_website' => $publicObservation['website'] ?? null,
            'source' => 'authorized_google',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function sourceComparison(ProfileSnapshot $snapshot, ?array $publicObservation): array
    {
        return [
            'sources' => [
                [
                    'name' => 'Google Business Profile (authorized)',
                    'provider' => 'bundle.social',
                    'status' => 'collected',
                    'observed_at' => $snapshot->captured_at?->toIso8601String(),
                    'verification' => 'authorized_management_read',
                ],
                [
                    'name' => 'Public Google listing',
                    'provider' => 'dataforseo',
                    'status' => $publicObservation === null ? 'not_collected' : 'collected',
                    'observed_at' => $publicObservation['observed_at'] ?? null,
                    'verification' => $publicObservation === null
                        ? 'External public research was unavailable for this connected audit.'
                        : 'public_observation',
                ],
            ],
            'field_comparison' => $this->fieldComparison($snapshot, $publicObservation),
            'fields' => collect((array) data_get($snapshot->normalized, 'field_observations', []))
                ->map(fn (array $observation, string $field): array => [
                    'field' => $field,
                    'state' => $observation['state'] ?? 'unknown',
                    'capability' => $observation['capability'] ?? 'unknown',
                    'observed_at' => $observation['observed_at'] ?? null,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<string, mixed>
     */
    private function businessData(ProfileSnapshot $snapshot, ?array $publicObservation): array
    {
        $normalized = (array) $snapshot->normalized;

        return [
            'profile' => Arr::only($normalized, [
                'business_name',
                'description',
                'website',
                'primary_phone',
                'address',
                'primary_category',
                'secondary_categories',
                'regular_hours',
                'special_hours',
                'service_items',
                'current_attributes',
                'media_count',
                'open_status',
            ]),
            'capability_matrix' => (array) $snapshot->capability_matrix,
            'search_keywords' => (array) data_get($normalized, 'search_keywords', []),
            'public_profile' => $publicObservation,
            'source' => 'bundle_social',
            'observed_at' => $snapshot->captured_at?->toIso8601String(),
            'verification_status' => 'authorized_management_read',
        ];
    }

    /**
     * @param  array{id: string, name: string, address: ?string}  $channel
     * @return array{place_id: ?string, cid: ?string, business_name: string, address: ?string, postal_code: ?string, locality: ?string, administrative_area: ?string, phone: ?string, website: ?string, category: ?string, location: ?array<string, mixed>, country_code: ?string, language_code: ?string}
     */
    private function publicIdentity(ProfileSnapshot $snapshot, array $channel): array
    {
        $normalized = (array) $snapshot->normalized;
        $coordinates = data_get($normalized, 'coordinates');
        $address = data_get($normalized, 'address');

        return [
            'place_id' => data_get($snapshot->provider_metadata, 'place_id'),
            'cid' => null,
            'business_name' => (string) data_get($normalized, 'business_name', $channel['name']),
            'address' => $this->displayAddress($normalized, $channel),
            'postal_code' => is_array($address) ? data_get($address, 'postalCode') : null,
            'locality' => is_array($address) ? data_get($address, 'locality') : null,
            'administrative_area' => is_array($address) ? data_get($address, 'administrativeArea') : null,
            'phone' => data_get($normalized, 'primary_phone'),
            'website' => data_get($normalized, 'website'),
            'category' => (string) data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name', '')),
            'location' => $this->normalizeCoordinates($coordinates),
            'country_code' => is_array($address) ? data_get($address, 'regionCode') : null,
            'language_code' => is_array($address) ? data_get($address, 'languageCode') : null,
        ];
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function normalizeCoordinates(mixed $coordinates): ?array
    {
        if (! is_array($coordinates)) {
            return null;
        }

        $latitude = data_get($coordinates, 'latitude', data_get($coordinates, 'lat'));
        $longitude = data_get($coordinates, 'longitude', data_get($coordinates, 'lng'));

        return is_numeric($latitude) && is_numeric($longitude)
            ? ['latitude' => (float) $latitude, 'longitude' => (float) $longitude]
            : null;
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
            'place_id' => $business['place_id'] ?? null,
            'cid' => $business['cid'] ?? null,
            'is_claimed' => $business['is_claimed'] ?? null,
            'observed_at' => $business['observed_at'] ?? null,
            'source' => $business['source'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $publicObservation
     * @return array<int, array<string, mixed>>
     */
    private function fieldComparison(ProfileSnapshot $snapshot, ?array $publicObservation): array
    {
        $normalized = (array) $snapshot->normalized;
        $region = (string) data_get($normalized, 'address.regionCode', 'US');

        $fields = [
            'business_name' => [data_get($normalized, 'business_name'), $publicObservation['business_name'] ?? null],
            'address' => [$this->displayAddress($normalized, ['id' => '', 'name' => '', 'address' => null]), $publicObservation['address'] ?? null],
            'category' => [data_get($normalized, 'primary_category.displayName', data_get($normalized, 'primary_category.name')), $publicObservation['category'] ?? null],
            'primary_phone' => [data_get($normalized, 'primary_phone'), $publicObservation['phone'] ?? null],
            'website' => [data_get($normalized, 'website'), $publicObservation['website'] ?? null],
            'rating' => [null, $publicObservation['rating'] ?? null],
            'review_count' => [null, $publicObservation['review_count'] ?? null],
        ];

        return collect($fields)
            ->map(fn (array $values, string $field): array => [
                'field' => $field,
                'authorized' => $values[0],
                'public' => $values[1],
                'conflict' => filled($values[0]) && filled($values[1])
                    && $this->fieldComparisonValue($field, $values[0], $region) !== $this->fieldComparisonValue($field, $values[1], $region),
            ])
            ->values()
            ->all();
    }

    private function fieldComparisonValue(string $field, mixed $value, string $region = 'US'): string
    {
        if ($field === 'primary_phone') {
            return app(PhoneNormalizer::class)->normalize((string) $value, $region);
        }

        return $this->comparisonValue($value);
    }

    private function comparisonValue(mixed $value): string
    {
        if (is_array($value)) {
            return mb_strtolower((string) preg_replace('/\s+/u', ' ', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        }

        return mb_strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', (string) $value));
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array{id: string, name: string, address: ?string}  $channel
     */
    private function displayAddress(array $normalized, array $channel): ?string
    {
        $address = data_get($normalized, 'address');

        if (is_array($address)) {
            $firstLine = (string) data_get($address, 'addressLines.0', '');

            if ($firstLine !== '') {
                return $firstLine;
            }

            $parts = collect([
                data_get($address, 'locality'),
                data_get($address, 'administrativeArea'),
                data_get($address, 'postalCode'),
            ])->filter()->values()->implode(', ');

            return $parts !== '' ? $parts : ($channel['address'] ?? null);
        }

        return is_string($address) && $address !== '' ? $address : ($channel['address'] ?? null);
    }
}
