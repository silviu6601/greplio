<?php

namespace App\Services\Greplio;

use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use App\Models\ReviewAnalysisResult;
use App\Models\User;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoException;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoGenerator;
use App\Services\Greplio\LocationSeoSuggestions\RuleBasedLocationSeoGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class LocationSeoSuggestionService
{
    public const DISCLAIMER = 'Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.';

    public function __construct(
        private OpenAiLocationSeoGenerator $openAiGenerator,
        private RuleBasedLocationSeoGenerator $ruleBasedGenerator,
        private LocationSeoEventOpportunityService $eventOpportunityService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function generateForLocation(Location $location, array $options = []): array
    {
        $eventBootstrap = $this->ensureSeasonalOpportunities($location, $options);
        $input = $this->safeInput($location);
        $requestedProvider = $this->requestedProvider($options['provider'] ?? null);
        $resolvedProvider = 'rule_based';
        $suggestions = [];
        $aiUsed = 0;
        $aiAttempted = 0;
        $aiSuccess = 0;
        $ruleBasedUsed = 0;
        $aiFallbacks = 0;
        $fallbackReason = null;
        $aiFailureDiagnostics = [];
        $aiSuggestionsReturned = 0;
        $aiSuggestionsAccepted = 0;
        $aiSuggestionsRejected = 0;
        $aiModel = $this->openAiGenerator->model();

        if ($requestedProvider === 'openai') {
            $aiAttempted = 1;
            $fallbackReason = $this->openAiUnavailableReason();

            if ($fallbackReason === null) {
                $resolvedProvider = 'openai_location_seo_v1';

                try {
                    $suggestions = $this->openAiGenerator->generate($input);
                    $aiSuggestionsReturned = count($suggestions);
                    $aiUsed = 1;
                    $aiSuccess = 1;
                } catch (OpenAiLocationSeoException $exception) {
                    $fallbackReason = $exception->safeReason;
                    $aiFailureDiagnostics = $exception->diagnostics;
                } catch (\Throwable $exception) {
                    $fallbackReason = $this->safeFailureReason($exception->getMessage(), 'OpenAI location SEO generation failed.');
                }
            }

            if ($fallbackReason === null && $resolvedProvider === 'openai_location_seo_v1') {
                $acceptedCount = collect($suggestions)
                    ->map(fn (array $suggestion): ?array => $this->sanitizeSuggestion($suggestion, $input))
                    ->filter()
                    ->count();
                $aiSuggestionsAccepted = $acceptedCount;
                $aiSuggestionsRejected = max(0, $aiSuggestionsReturned - $acceptedCount);

                if ($acceptedCount === 0) {
                    $fallbackReason = 'openai_unsafe_or_empty_suggestions';
                    $aiSuccess = 0;
                    $aiFailureDiagnostics = [
                        'ai_suggestions_returned' => $aiSuggestionsReturned,
                        'ai_suggestions_accepted' => 0,
                        'ai_suggestions_rejected' => $aiSuggestionsReturned,
                    ];
                }
            }

            if ($fallbackReason !== null) {
                $resolvedProvider = 'rule_based_fallback';
                $suggestions = $this->ruleBasedGenerator->generate($input);
                $ruleBasedUsed = 1;
                $aiFallbacks = 1;
            }
        } else {
            $suggestions = $this->ruleBasedGenerator->generate($input);
            $ruleBasedUsed = 1;
        }

        $metadata = $this->generationMetadata($input, $requestedProvider, $resolvedProvider, $aiAttempted === 1, $aiSuccess === 1, $fallbackReason, $aiModel, $aiFailureDiagnostics, $aiSuggestionsReturned, $aiSuggestionsAccepted, $aiSuggestionsRejected, $options['trigger'] ?? null);

        if ($options['dry_run'] ?? false) {
            $sanitized = collect($suggestions)
                ->map(fn (array $suggestion): ?array => $this->sanitizeSuggestion($suggestion, $input))
                ->filter();

            return $this->resultCounts($sanitized->all(), 0, $resolvedProvider, $aiUsed, $ruleBasedUsed, $aiFallbacks, $sanitized->count(), 0, $metadata, $requestedProvider, $aiAttempted, $aiSuccess);
        }

        $generated = 0;
        $created = 0;
        $updated = 0;
        $providerUpgraded = 0;
        $unchanged = 0;
        $skipped = 0;
        $storedSuggestions = [];

        foreach ($suggestions as $suggestion) {
            $sanitized = $this->sanitizeSuggestion($suggestion, $input);

            if ($sanitized === null) {
                $skipped++;

                continue;
            }

            $hash = $this->inputHash($location, $sanitized);
            $event = $this->matchingEvent($location, $sanitized);
            $snapshot = LocationSeoSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();

            $record = $this->suggestionRecord($location, $sanitized, $hash, (bool) ($options['force'] ?? false), $requestedProvider);
            $wasExisting = $record->exists;
            $previousProvider = $record->ai_provider;

            $record->fill([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'suggestion_type' => $sanitized['suggestion_type'],
                'input_hash' => $hash,
                'location_seo_snapshot_id' => $snapshot?->id,
                'location_seo_event_opportunity_id' => $event?->id,
                'priority' => $sanitized['priority'],
                'status' => 'suggested',
                'title' => $sanitized['title'],
                'summary' => $sanitized['summary'],
                'suggested_post_title' => $sanitized['suggested_post_title'] ?? null,
                'suggested_post_text' => $sanitized['suggested_post_text'] ?? null,
                'suggested_post_short_text' => $sanitized['suggested_post_short_text'] ?? null,
                'suggested_article_text' => $sanitized['suggested_article_text'] ?? null,
                'suggested_photo_brief' => $sanitized['suggested_photo_brief'] ?? null,
                'suggested_alt_text' => $sanitized['suggested_alt_text'] ?? null,
                'suggested_article_outline' => $sanitized['suggested_article_outline'] ?? null,
                'suggested_keywords' => $sanitized['suggested_keywords'] ?? null,
                'suggested_hashtags' => $sanitized['suggested_hashtags'] ?? null,
                'suggested_local_keywords' => $sanitized['suggested_local_keywords'] ?? null,
                'suggested_cta' => $sanitized['suggested_cta'] ?? null,
                'suggested_timing' => $sanitized['suggested_timing'] ?? null,
                'suggested_posting_date' => $sanitized['suggested_posting_date'] ?? null,
                'suggested_posting_time' => $sanitized['suggested_posting_time'] ?? null,
                'seo_score' => $sanitized['seo_score'] ?? null,
                'seo_notes' => $sanitized['seo_notes'] ?? null,
                'compliance_warnings' => $sanitized['compliance_warnings'] ?? null,
                'reason' => $sanitized['reason'] ?? null,
                'evidence' => $sanitized['evidence'] ?? [],
                'source_event_title' => $sanitized['source_event_title'] ?? null,
                'source_event_date' => $sanitized['source_event_date'] ?? null,
                'source_domain' => $sanitized['source_domain'] ?? $event?->source_domain,
                'ai_provider' => $resolvedProvider,
                'ai_model' => str_starts_with($resolvedProvider, 'openai') || $resolvedProvider === 'rule_based_fallback' ? $aiModel : null,
                'prompt_version' => config('services.greplio.location_seo_expert_mode_enabled', true)
                    ? (string) config('services.greplio.location_seo_expert_prompt_version', 'v1')
                    : (string) config('services.greplio.location_seo_prompt_version', 'v1'),
                'generated_at' => now(),
                'metadata' => $metadata,
            ])->save();

            if (! $wasExisting) {
                $created++;
            } elseif ($record->wasChanged()) {
                $updated++;
            } else {
                $unchanged++;
            }

            if ($wasExisting && ! str_starts_with((string) $previousProvider, 'openai') && str_starts_with($resolvedProvider, 'openai')) {
                $providerUpgraded++;
            }

            $generated++;
            $storedSuggestions[] = $sanitized;
        }

        if (str_starts_with($resolvedProvider, 'openai')) {
            $aiSuccess = $generated > 0 ? 1 : 0;
        }

        if ($aiAttempted === 1) {
            $metadata['ai_suggestions_accepted'] = $aiSuggestionsAccepted;
            $metadata['ai_suggestions_rejected'] = $aiSuggestionsRejected;
        }

        // Post-generation: auto-reclassify seasonal suggestions
        app(LocationSeoSeasonalSuggestionReclassificationService::class)
            ->reclassify($location->tenant_id, false);

        return $this->resultCounts($storedSuggestions, $skipped, $resolvedProvider, $aiUsed, $ruleBasedUsed, $aiFallbacks, $generated, $updated, $metadata, $requestedProvider, $aiAttempted, $aiSuccess, $created, $providerUpgraded, $unchanged, $eventBootstrap);
    }

    /**
     * @return array<string, mixed>
     */

    /**
     * Generate a single suggestion from a specific event opportunity only.
     * Does NOT regenerate all location suggestions.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function generateFromEventOpportunity(LocationSeoEventOpportunity $eventOpportunity, array $options = []): array
    {
        $location = $eventOpportunity->location;
        if ($location === null) {
            return ['error' => 'Event opportunity has no associated location.'];
        }

        $input = $this->safeInput($location);

        $input['events'] = [[
            'id' => $eventOpportunity->id,
            'source_type' => $eventOpportunity->source_type,
            'title' => $eventOpportunity->title,
            'summary' => $eventOpportunity->summary,
            'event_date' => $eventOpportunity->event_date?->toDateString(),
            'source_url' => $eventOpportunity->source_url,
            'source_domain' => $eventOpportunity->source_domain,
            'relevance_score' => $eventOpportunity->relevance_score,
            'confidence_score' => $eventOpportunity->confidence_score,
        ]];

        // Include Brand Voice and business context
        $tenant = $location->tenant;
        $brandVoice = $tenant?->brandVoiceSetting;
        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $location->tenant_id)->first();
        $input['brand_voice'] = [
            'business_type' => $industry?->industry ?? 'other',
            'tone' => $brandVoice?->tone,
            'approved_phrases' => $brandVoice?->approved_phrases ?? [],
            'forbidden_phrases' => $brandVoice?->forbidden_phrases ?? [],
            'compliance_notes' => $brandVoice?->compliance_notes,
        ];
        $input['business_fit'] = $eventOpportunity->business_fit;
        $input['business_fit_score'] = $eventOpportunity->business_fit_score;

        $requestedProvider = $this->requestedProvider($options['provider'] ?? null);
        $resolvedProvider = 'rule_based';
        $suggestions = [];

        if ($requestedProvider === 'openai' && $this->openAiUnavailableReason() === null) {
            $resolvedProvider = 'openai_location_seo_v1';
            try {
                $suggestions = $this->openAiGenerator->generate($input);
            } catch (Throwable) {
                $resolvedProvider = 'rule_based_fallback';
                $suggestions = $this->ruleBasedGenerator->generate($input);
            }
        } else {
            $suggestions = $this->ruleBasedGenerator->generate($input);
        }

        if ($options['dry_run'] ?? false) {
            $sanitized = collect($suggestions)
                ->map(fn (array $suggestion): ?array => $this->sanitizeSuggestion($suggestion, $input))
                ->filter();

            return [
                'generated' => $sanitized->count(),
                'suggestions' => $sanitized->values()->all(),
                'provider' => $resolvedProvider,
            ];
        }

        $generated = 0;
        foreach ($suggestions as $suggestion) {
            $sanitized = $this->sanitizeSuggestion($suggestion, $input);
            if ($sanitized === null) {
                continue;
            }

            $hash = $this->inputHash($location, $sanitized);

            $record = LocationSeoSuggestion::query()->firstOrNew([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'suggestion_type' => $sanitized['suggestion_type'],
                'input_hash' => $hash,
            ]);

            $record->fill([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'location_seo_event_opportunity_id' => $eventOpportunity->id,
                'suggestion_type' => $sanitized['suggestion_type'],
                'input_hash' => $hash,
                'priority' => $sanitized['priority'],
                'status' => $this->suggestionStatusForEvent($eventOpportunity),
                'title' => $sanitized['title'],
                'summary' => $sanitized['summary'],
                'source_event_title' => $sanitized['source_event_title'] ?? $eventOpportunity->title,
                'source_event_date' => $sanitized['source_event_date'] ?? $eventOpportunity->event_date?->toDateString(),
                'source_domain' => $sanitized['source_domain'] ?? $eventOpportunity->source_domain,
                'seo_score' => $sanitized['seo_score'] ?? null,
                'seo_notes' => $sanitized['seo_notes'] ?? null,
                'compliance_warnings' => $sanitized['compliance_warnings'] ?? null,
                'evidence' => $sanitized['evidence'] ?? [],
                'ai_provider' => $resolvedProvider,
                'ai_model' => str_starts_with($resolvedProvider, 'openai') ? $this->openAiGenerator->model() : null,
                'generated_at' => now(),
                'metadata' => [
                    'disclaimer' => self::DISCLAIMER,
                    'generation_trigger' => 'single_event_opportunity',
                    'event_opportunity_id' => $eventOpportunity->id,
                    'source_event_actionability' => $eventOpportunity->actionability,
                ],
                'content_quality_flags' => $this->suggestionQualityFlagsForEvent($eventOpportunity),
            ])->save();

            $generated++;
        }

        if ($generated > 0) {
            $eventOpportunity->update(['status' => 'suggested']);
        }

        return [
            'generated' => $generated,
            'provider' => $resolvedProvider,
            'event_opportunity_id' => $eventOpportunity->id,
        ];
    }

    private function suggestionStatusForEvent(LocationSeoEventOpportunity $eventOpportunity): string
    {
        if ($eventOpportunity->actionability === 'needs_verification' || $eventOpportunity->verification_required) {
            return 'needs_verification';
        }

        return 'suggested';
    }

    /**
     * @return array<int, string>
     */
    private function suggestionQualityFlagsForEvent(LocationSeoEventOpportunity $eventOpportunity): array
    {
        $flags = [];

        if ($eventOpportunity->actionability === 'needs_verification' || $eventOpportunity->verification_required) {
            $flags[] = 'needs_verification';
            $flags[] = 'not_ready_to_publish';
        }

        if (in_array($eventOpportunity->actionability, ['source_page_only', 'outdated', 'weak'], true)) {
            $flags[] = 'generated_from_weak_event_opportunity';
        }

        return array_values(array_unique($flags));
    }

    public function diagnostics(?string $requestedProvider = null): array
    {
        $requestedProvider = $this->requestedProvider($requestedProvider);

        return [
            'requested_provider' => $requestedProvider,
            'resolved_provider' => $requestedProvider === 'openai' && $this->openAiUnavailableReason() === null ? 'openai_location_seo_v1' : 'rule_based',
            'ai_enabled' => (bool) config('services.greplio.location_seo_ai_enabled', true),
            'has_openai_key' => filled($this->openAiGenerator->apiKey()),
            'has_model' => filled($this->openAiGenerator->model()),
            'model' => $this->openAiGenerator->model(),
            'openai_base_url' => $this->redactedBaseUrl($this->openAiGenerator->baseUrl()),
            'openai_timeout' => $this->openAiGenerator->timeout(),
            'openai_connect_timeout' => $this->openAiGenerator->connectTimeout(),
            'openai_retries' => $this->openAiGenerator->retries(),
            'openai_max_output_tokens' => $this->openAiGenerator->maxOutputTokens(),
            'openai_reasoning_effort' => $this->openAiGenerator->reasoningEffort(),
        ];
    }

    private function requestedProvider(mixed $provider): string
    {
        $provider = (string) ($provider ?: config('services.greplio.location_seo_provider', 'openai'));

        return in_array($provider, ['openai', 'rule_based'], true) ? $provider : 'rule_based';
    }

    private function openAiUnavailableReason(): ?string
    {
        if (! (bool) config('services.greplio.location_seo_ai_enabled', true)) {
            return 'Location SEO AI is disabled.';
        }

        if (blank($this->openAiGenerator->apiKey())) {
            return 'OpenAI API key is not configured.';
        }

        if (blank($this->openAiGenerator->model())) {
            return 'OpenAI model is not configured.';
        }

        return null;
    }

    private function safeFailureReason(string $message, string $fallback): string
    {
        $lower = Str::of($message)->lower();

        if ($lower->contains(['timed out', 'timeout', 'curl error 28'])) {
            return 'openai_timeout';
        }

        if ($lower->contains(['could not resolve', 'connection', 'network'])) {
            return 'openai_network_error';
        }

        return $fallback === '' ? 'openai_unknown_error' : 'openai_unknown_error';
    }

    private function redactedBaseUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return $host === null ? '[configured]' : 'https://'.$host.'/...';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function generationMetadata(array $input, string $requestedProvider, string $resolvedProvider, bool $aiAttempted, bool $aiSuccess, ?string $fallbackReason, string $aiModel, array $aiFailureDiagnostics = [], int $aiSuggestionsReturned = 0, int $aiSuggestionsAccepted = 0, int $aiSuggestionsRejected = 0, ?string $generationTrigger = null): array
    {
        return [
            'disclaimer' => self::DISCLAIMER,
            'generation_trigger' => $generationTrigger,
            'ai_enabled_source' => 'env',
            'safe_input_hash' => hash('sha256', json_encode($input)),
            'requested_provider' => $requestedProvider,
            'resolved_provider' => $resolvedProvider,
            'provider_requested' => $requestedProvider,
            'provider_resolved' => $resolvedProvider,
            'ai_attempted' => $aiAttempted,
            'ai_failed' => $aiAttempted && ! $aiSuccess,
            'ai_failure_reason' => $fallbackReason,
            'ai_provider' => $aiAttempted ? 'openai' : null,
            'ai_model' => $aiModel,
            'fallback_used' => $fallbackReason !== null,
            'ai_suggestions_returned' => $aiSuggestionsReturned,
            'ai_suggestions_accepted' => $aiSuggestionsAccepted,
            'ai_suggestions_rejected' => $aiSuggestionsRejected,
            'openai_response_diagnostics' => $this->safeOpenAiDiagnostics($aiFailureDiagnostics),
        ];
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     * @return array<string, mixed>
     */
    private function safeOpenAiDiagnostics(array $diagnostics): array
    {
        return collect($diagnostics)
            ->only([
                'http_status',
                'response_status',
                'output_item_count',
                'content_item_count',
                'content_types',
                'finish_reason',
                'incomplete_reason',
                'refusal_present',
                'output_text_present',
                'text_length',
                'json_parse_error_code',
                'json_parse_error_category',
                'starts_with',
                'ends_with',
                'max_output_tokens_sent',
                'reasoning_effort',
                'request_suggestion_limit',
                'ai_suggestions_returned',
                'ai_suggestions_accepted',
                'ai_suggestions_rejected',
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function ensureSeasonalOpportunities(Location $location, array $options): array
    {
        if (! (bool) config('services.greplio.location_seo_event_intelligence_enabled', true)) {
            return ['seasonal_created' => 0, 'seasonal_duplicates_skipped' => 0, 'triggered' => false];
        }

        $hasOpportunities = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->exists();

        if ($hasOpportunities || ($options['dry_run'] ?? false)) {
            return ['seasonal_created' => 0, 'seasonal_duplicates_skipped' => 0, 'triggered' => false];
        }

        $result = $this->eventOpportunityService->discoverForLocation($location, [
            'seasonal_only' => true,
            'lookahead_days' => (int) config('services.greplio.location_seo_event_lookahead_days', 45),
        ]);

        return [
            'seasonal_created' => $result['seasonal_opportunities_created'] ?? 0,
            'seasonal_duplicates_skipped' => $result['seasonal_duplicates_skipped'] ?? 0,
            'triggered' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function suggestionRecord(Location $location, array $sanitized, string $hash, bool $force, string $requestedProvider): LocationSeoSuggestion
    {
        if ($force && $requestedProvider === 'openai') {
            $query = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('suggestion_type', $sanitized['suggestion_type']);

            if (filled($sanitized['source_event_title'] ?? null)) {
                $query->where('source_event_title', $sanitized['source_event_title']);
            } else {
                $query->whereNull('source_event_title');
            }

            $existing = $query->orderByRaw("case when ai_provider in ('rule_based', 'rule_based_fallback') then 0 else 1 end")
                ->latest('generated_at')
                ->first();

            if ($existing instanceof LocationSeoSuggestion) {
                return $existing;
            }
        }

        return LocationSeoSuggestion::query()->firstOrNew([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => $sanitized['suggestion_type'],
            'input_hash' => $hash,
        ]);
    }

    public function updateStatus(LocationSeoSuggestion $suggestion, string $status, ?User $user = null, ?string $message = null): LocationSeoSuggestion
    {
        $from = $suggestion->status;
        $suggestion->update([
            'status' => $status,
            'completed_at' => $status === 'completed' ? now() : $suggestion->completed_at,
            'completed_by' => $status === 'completed' ? $user?->id : $suggestion->completed_by,
        ]);

        LocationSeoSuggestionEvent::query()->create([
            'tenant_id' => $suggestion->tenant_id,
            'location_id' => $suggestion->location_id,
            'location_seo_suggestion_id' => $suggestion->id,
            'user_id' => $user?->id,
            'event_type' => 'status_changed',
            'from_status' => $from,
            'to_status' => $status,
            'message' => $message,
            'metadata' => ['safe' => true],
        ]);

        return $suggestion->refresh();
    }

    public function recordCopyEvent(LocationSeoSuggestion $suggestion, string $eventType, ?User $user = null): void
    {
        LocationSeoSuggestionEvent::query()->create([
            'tenant_id' => $suggestion->tenant_id,
            'location_id' => $suggestion->location_id,
            'location_seo_suggestion_id' => $suggestion->id,
            'user_id' => $user?->id,
            'event_type' => $eventType,
            'message' => null,
            'metadata' => ['safe' => true],
        ]);
    }

    public function safeInput(Location $location): array
    {
        $snapshot = LocationSeoSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
        $growthPlan = LocationGrowthPlan::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->first();
        $events = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ['discovered', 'suggested'])
            ->where(function ($query): void {
                $query->whereNull('event_date')->orWhereDate('event_date', '>=', now()->toDateString());
            })
            ->orderByRaw('event_date is null, event_date asc')
            ->limit(10)
            ->get();
        $reviewTopics = $this->reviewTopics($location);

        return [
            'tenant_id' => $location->tenant_id,
            'location' => [
                'id' => $location->id,
                'name' => $location->name,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
            ],
            'profile' => [
                'categories' => $snapshot?->categories ?? [],
                'profile_completeness_score' => $snapshot?->profile_completeness_score,
                'missing_profile_fields' => $snapshot?->missing_profile_fields ?? [],
                'main_image_present' => $snapshot?->main_image_present,
                'logo_present' => $snapshot?->logo_present,
                'total_photos' => $snapshot?->total_photos,
                'rating' => $snapshot?->rating,
                'review_count' => $snapshot?->review_count,
            ],
            'post_cadence' => [
                'posts_count' => $snapshot?->posts_count ?? 0,
                'latest_post_at' => $snapshot?->latest_post_at?->toDateString(),
                'days_since_latest_post' => $snapshot?->effectiveDaysSinceLatestPost(),
            ],
            'latest_posts' => LocationBusinessPost::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('post_date')
                ->limit(5)
                ->get()
                ->map(fn (LocationBusinessPost $post): array => [
                    'post_text_preview' => str((string) $post->post_text)->limit(180, '')->toString(),
                    'post_date' => $post->post_date?->toDateString(),
                    'post_type' => $post->post_type,
                    'image_count' => $post->image_count,
                ])
                ->all(),
            'review_topics' => $reviewTopics,
            'growth_plan' => [
                'planned_services' => $this->safeList($growthPlan?->planned_services),
                'planned_products' => $this->safeList($growthPlan?->planned_products),
                'planned_offers' => $this->safeList($growthPlan?->planned_offers),
                'planned_events' => $this->safeList($growthPlan?->planned_events),
                'notes' => str((string) $growthPlan?->notes)->limit(500, '')->toString(),
            ],
            'events' => $events->map(fn (LocationSeoEventOpportunity $event): array => [
                'id' => $event->id,
                'source_type' => $event->source_type,
                'title' => $event->title,
                'summary' => $event->summary,
                'event_date' => $event->event_date?->toDateString(),
                'source_url' => $event->source_url,
                'source_domain' => $event->source_domain,
                'relevance_score' => $event->relevance_score,
                'confidence_score' => $event->confidence_score,
            ])->all(),
            'safety' => [
                'disclaimer' => self::DISCLAIMER,
                'no_google_auto_posting' => true,
                'normalized_public_business_signals_only' => true,
            ],
        ];
    }

    /**
     * @return array{positive_topics: array<int, string>, low_rating_issues: array<int, string>}
     */
    private function reviewTopics(Location $location): array
    {
        $analyses = ReviewAnalysisResult::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('analyzed_at')
            ->limit(50)
            ->get();

        return [
            'positive_topics' => $analyses->where('sentiment', 'positive')->pluck('topics')->flatten()->filter()->unique()->take(5)->values()->all(),
            'low_rating_issues' => $analyses->whereIn('sentiment', ['negative', 'mixed'])->pluck('complaint_categories')->flatten()->filter()->unique()->take(5)->values()->all(),
        ];
    }

    /**
     * @param  array<int, mixed>|null  $value
     * @return array<int, string>
     */
    private function safeList(?array $value): array
    {
        return collect($value ?? [])
            ->filter(fn (mixed $item): bool => is_string($item) && filled($item))
            ->map(fn (string $item): string => str($item)->limit(160, '')->toString())
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    private function sanitizeSuggestion(array $suggestion, array $input): ?array
    {
        $type = (string) ($suggestion['type'] ?? $suggestion['suggestion_type'] ?? '');
        $allowedTypes = ['google_post', 'photo', 'article', 'offer', 'event', 'product_service', 'profile_optimization', 'review_driven_content', 'seasonal_content', 'local_event_content'];

        if (! in_array($type, $allowedTypes, true) || blank($suggestion['title'] ?? null) || blank($suggestion['summary'] ?? null)) {
            return null;
        }

        if ($type === 'local_event_content' && ! $this->hasMatchingInputEvent($suggestion, $input, 'local_event_search')) {
            return null;
        }

        if ($type === 'seasonal_content' && filled($suggestion['source_event_title'] ?? null) && ! $this->hasMatchingInputEvent($suggestion, $input, 'seasonal_calendar')) {
            return null;
        }

        if (in_array($type, ['offer', 'event', 'product_service'], true) && ! $this->hasGrowthPlanSupport($type, $input)) {
            $suggestion['suggested_post_text'] = 'If this is planned and approved, consider posting: '.(string) ($suggestion['suggested_post_text'] ?? $suggestion['summary']);
            $suggestion['compliance_warnings'][] = 'Offer, event, product, or service was not found in the Growth Plan. Treat this as conditional until approved.';
        }

        $suggestion = $this->ensurePostPackage($suggestion, $type, $input);

        $textFields = [
            'title',
            'summary',
            'suggested_post_title',
            'suggested_post_text',
            'suggested_post_short_text',
            'suggested_article_text',
            'suggested_photo_brief',
            'suggested_alt_text',
            'suggested_cta',
            'suggested_timing',
            'suggested_posting_time',
            'reason',
        ];
        foreach ($textFields as $field) {
            if (isset($suggestion[$field])) {
                $limit = $field === 'suggested_article_text' ? 6000 : 2000;
                $suggestion[$field] = $this->sanitizeText((string) $suggestion[$field], $limit);
            }
        }

        $sourceUrl = $suggestion['source_url'] ?? null;
        $sourceDomain = is_string($sourceUrl) && Str::of($sourceUrl)->startsWith(['https://', 'http://'])
            ? Str::of((string) parse_url($sourceUrl, PHP_URL_HOST))->remove('www.')->lower()->toString()
            : ($suggestion['source_domain'] ?? null);

        return [
            'suggestion_type' => $type,
            'priority' => in_array($suggestion['priority'] ?? 'medium', ['low', 'medium', 'high', 'critical'], true) ? $suggestion['priority'] : 'medium',
            'title' => (string) $suggestion['title'],
            'summary' => (string) $suggestion['summary'],
            'suggested_post_title' => $suggestion['suggested_post_title'] ?? $suggestion['post_title'] ?? $suggestion['title'],
            'suggested_post_text' => $suggestion['suggested_post_text'] ?? null,
            'suggested_post_short_text' => $suggestion['suggested_post_short_text'] ?? null,
            'suggested_article_text' => $suggestion['suggested_article_text'] ?? null,
            'suggested_photo_brief' => $suggestion['suggested_photo_brief'] ?? null,
            'suggested_alt_text' => $suggestion['suggested_alt_text'] ?? null,
            'suggested_article_outline' => array_values((array) ($suggestion['suggested_article_outline'] ?? [])),
            'suggested_keywords' => $this->safeStringList((array) ($suggestion['suggested_keywords'] ?? $suggestion['suggested_local_keywords'] ?? []), 8),
            'suggested_hashtags' => $this->safeHashtags((array) ($suggestion['suggested_hashtags'] ?? [])),
            'suggested_local_keywords' => $this->safeStringList((array) ($suggestion['suggested_local_keywords'] ?? $suggestion['suggested_keywords'] ?? []), 8),
            'suggested_cta' => $suggestion['suggested_cta'] ?? null,
            'suggested_timing' => $suggestion['suggested_timing'] ?? null,
            'suggested_posting_date' => $this->dateOrNull($suggestion['suggested_posting_date'] ?? null),
            'suggested_posting_time' => $suggestion['suggested_posting_time'] ?? null,
            'seo_score' => $this->seoScore($suggestion['seo_score'] ?? null),
            'seo_notes' => $this->safeStringList((array) ($suggestion['seo_notes'] ?? []), 8, 240),
            'compliance_warnings' => $this->safeStringList((array) ($suggestion['compliance_warnings'] ?? []), 8, 240),
            'reason' => $suggestion['reason'] ?? null,
            'evidence' => $this->safeEvidence((array) ($suggestion['evidence'] ?? [])),
            'source_event_title' => $suggestion['source_event_title'] ?? null,
            'source_event_date' => $suggestion['source_event_date'] ?? null,
            'source_domain' => $sourceDomain,
        ];
    }

    private function sanitizeText(string $text, int $limit = 2000): string
    {
        return Str::of($text)
            ->replace(['AI says', 'AI generated', 'raw payload', 'api key', 'secret token', 'guaranteed cure', 'guaranteed results'], ['Suggested', 'Draft', 'source data', '[redacted]', '[redacted]', 'educational information', 'expected results may vary'])
            ->limit($limit, '')
            ->toString();
    }

    /**
     * @param  array<int, mixed>  $evidence
     * @return array<int, array{source: string, detail: string}>
     */
    private function safeEvidence(array $evidence): array
    {
        return collect($evidence)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): array => [
                'source' => (string) ($row['source'] ?? 'unknown'),
                'detail' => str((string) ($row['detail'] ?? ''))->limit(500, '')->toString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function ensurePostPackage(array $suggestion, string $type, array $input): array
    {
        $postTypes = ['google_post', 'seasonal_content', 'local_event_content', 'review_driven_content', 'offer', 'event', 'product_service'];

        if (! in_array($type, $postTypes, true)) {
            return $suggestion;
        }

        $businessName = (string) data_get($input, 'location.name', 'the business');
        $city = (string) (data_get($input, 'location.city') ?: 'your area');
        $category = (string) (data_get($input, 'profile.categories.0') ?: 'local business');
        $keywords = $this->safeStringList((array) ($suggestion['suggested_local_keywords'] ?? $suggestion['suggested_keywords'] ?? [
            $category,
            trim($category.' '.$city),
            trim($city.' local business'),
        ]), 5);
        $title = (string) ($suggestion['suggested_post_title'] ?? $suggestion['post_title'] ?? $suggestion['title']);
        $cta = (string) ($suggestion['suggested_cta'] ?? 'Contact us to learn more');
        $sourceContext = filled($suggestion['source_event_title'] ?? null)
            ? ' This uses '.($suggestion['source_event_title']).' as context only; confirm all details before publishing.'
            : '';

        $suggestion['suggested_post_title'] ??= $title;
        $suggestion['suggested_post_text'] ??= "{$title}\n\n{$businessName} in {$city} is sharing a practical update for local customers. This post connects {$category} expertise with timely customer needs and uses grounded local terms like ".implode(', ', array_slice($keywords, 0, 3)).".\n\n{$cta}.{$sourceContext}";
        $suggestion['suggested_post_short_text'] ??= "{$businessName} in {$city}: {$suggestion['summary']} {$cta}.";
        $suggestion['suggested_photo_brief'] ??= "Use a real, current photo from {$businessName} that clearly matches this post: storefront, team, product/service setup, or customer-facing detail.";
        $suggestion['suggested_alt_text'] ??= "{$businessName} {$category} in {$city} related to {$title}.";
        $suggestion['suggested_cta'] ??= $cta;
        $suggestion['suggested_local_keywords'] ??= $keywords;
        $suggestion['suggested_keywords'] ??= $keywords;
        $suggestion['suggested_hashtags'] ??= $this->hashtagsFromKeywords($keywords);
        $suggestion['suggested_posting_date'] ??= now()->addDay()->toDateString();
        $suggestion['suggested_posting_time'] ??= '09:00';
        $suggestion['suggested_timing'] ??= 'Post during normal customer planning hours.';
        $suggestion['seo_score'] ??= 80;
        $suggestion['seo_notes'] ??= [
            'Uses business name, city, and category naturally.',
            'Keeps local keywords grounded and avoids keyword stuffing.',
        ];
        $suggestion['compliance_warnings'] ??= [
            'Confirm all event, offer, service, and photo details before publishing manually.',
        ];

        if (in_array($type, ['article', 'review_driven_content', 'seasonal_content'], true)) {
            $suggestion['suggested_article_text'] ??= "{$title}\n\nPeople in {$city} often look for clear, local information before choosing a {$category}. {$businessName} can use this topic to explain what customers should know, what to expect, and how the timing connects to real local needs.\n\nKeep the content factual, avoid unsupported claims, and invite readers to take the next step. {$cta}.";
        }

        return $suggestion;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function safeStringList(array $values, int $limit = 8, int $textLimit = 80): array
    {
        return collect($values)
            ->filter(fn (mixed $value): bool => is_string($value) || is_numeric($value))
            ->map(fn (mixed $value): string => str((string) $value)->squish()->limit($textLimit, '')->toString())
            ->filter()
            ->unique()
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, mixed>  $hashtags
     * @return array<int, string>
     */
    private function safeHashtags(array $hashtags): array
    {
        return collect($hashtags)
            ->filter(fn (mixed $value): bool => is_string($value))
            ->map(function (string $hashtag): string {
                $clean = Str::of($hashtag)->trim()->replaceMatches('/[^A-Za-z0-9#]/', '');

                return $clean->startsWith('#') ? $clean->toString() : '#'.$clean->toString();
            })
            ->filter(fn (string $hashtag): bool => strlen($hashtag) >= 4 && strlen($hashtag) <= 40)
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    private function hashtagsFromKeywords(array $keywords): array
    {
        return $this->safeHashtags(collect($keywords)
            ->take(3)
            ->map(fn (string $keyword): string => '#'.Str::of($keyword)->title()->replaceMatches('/[^A-Za-z0-9]/', '')->toString())
            ->all());
    }

    private function dateOrNull(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function seoScore(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(0, min(100, (int) $value));
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @param  array<string, mixed>  $input
     */
    private function hasMatchingInputEvent(array $suggestion, array $input, string $sourceType): bool
    {
        $title = (string) ($suggestion['source_event_title'] ?? '');

        if (blank($title)) {
            return false;
        }

        return collect((array) data_get($input, 'events', []))
            ->contains(fn (array $event): bool => ($event['source_type'] ?? null) === $sourceType && ($event['title'] ?? null) === $title);
    }

    /**
     * @param  array<int, array<string, mixed>>  $suggestions
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function resultCounts(array $suggestions, int $skipped, string $provider, int $aiUsed, int $ruleBasedUsed, int $aiFallbacks, ?int $generated = null, int $updated = 0, array $metadata = [], string $requestedProvider = 'rule_based', int $aiAttempted = 0, int $aiSuccess = 0, int $created = 0, int $providerUpgraded = 0, int $unchanged = 0, array $eventBootstrap = []): array
    {
        return [
            'generated' => $generated ?? count($suggestions),
            'created' => $created,
            'updated' => $updated,
            'provider_upgraded' => $providerUpgraded,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'provider' => $provider,
            'requested_provider' => $requestedProvider,
            'resolved_provider' => $provider,
            'post_drafts_created' => collect($suggestions)->whereNotNull('suggested_post_text')->count(),
            'photo_briefs_created' => collect($suggestions)->whereNotNull('suggested_photo_brief')->count(),
            'article_drafts_created' => collect($suggestions)->whereNotNull('suggested_article_text')->count(),
            'ai_used' => $aiUsed,
            'ai_attempted' => $aiAttempted,
            'ai_success' => $aiSuccess,
            'rule_based_used' => $ruleBasedUsed,
            'ai_fallbacks' => $aiFallbacks,
            'fallback_reasons' => filled($metadata['ai_failure_reason'] ?? null) ? [(string) $metadata['ai_failure_reason'] => 1] : [],
            'openai_response_diagnostics' => (array) ($metadata['openai_response_diagnostics'] ?? []),
            'ai_suggestions_returned' => (int) ($metadata['ai_suggestions_returned'] ?? 0),
            'ai_suggestions_accepted' => (int) ($metadata['ai_suggestions_accepted'] ?? 0),
            'ai_suggestions_rejected' => (int) ($metadata['ai_suggestions_rejected'] ?? 0),
            'event_bootstrap' => $eventBootstrap,
            'metadata' => $metadata,
        ];
    }

    private function hasGrowthPlanSupport(string $type, array $input): bool
    {
        return match ($type) {
            'offer' => count((array) data_get($input, 'growth_plan.planned_offers')) > 0,
            'event' => count((array) data_get($input, 'growth_plan.planned_events')) > 0,
            'product_service' => count((array) data_get($input, 'growth_plan.planned_services')) > 0 || count((array) data_get($input, 'growth_plan.planned_products')) > 0,
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $suggestion
     */
    private function inputHash(Location $location, array $suggestion): string
    {
        return hash('sha256', json_encode([
            'location_id' => $location->id,
            'type' => $suggestion['suggestion_type'],
            'title' => $suggestion['title'],
            'event' => $suggestion['source_event_title'] ?? null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $suggestion
     */
    private function matchingEvent(Location $location, array $suggestion): ?LocationSeoEventOpportunity
    {
        if (blank($suggestion['source_event_title'] ?? null)) {
            return null;
        }

        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('title', $suggestion['source_event_title'])
            ->first();
    }
}
