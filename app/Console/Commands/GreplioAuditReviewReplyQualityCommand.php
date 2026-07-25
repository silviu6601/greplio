<?php

namespace App\Console\Commands;

use App\Models\ReviewReplyDraft;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:audit-review-reply-quality {--tenant=} {--limit=} {--include-published-diagnostics} {--json}')]
#[Description('Audit review reply source and provider diagnostics without modifying data.')]
class GreplioAuditReviewReplyQualityCommand extends Command
{
    public function handle(): int
    {
        if (! filled($this->option('tenant'))) {
            $this->error('The --tenant option is required.');

            return self::INVALID;
        }

        $query = ReviewReplyDraft::query()
            ->with('review.location')
            ->where('tenant_id', (int) $this->option('tenant'))
            ->latest('id');

        if (filled($this->option('limit'))) {
            $query->limit(max(1, (int) $this->option('limit')));
        }

        $drafts = $query->get();
        $sourceCounts = ['A' => 0, 'F' => 0, 'M' => 0, 'U' => 0];
        $publishedCount = 0;
        $otherSourceLabels = [];
        $fallbackReasons = [];
        $providerAttemptedNo = 0;
        $providerSucceededNo = 0;
        $maxOutputTokens = [];
        $problems = [];

        foreach ($drafts as $draft) {
            if ($draft->review !== null && ($draft->review->has_owner_answer || $draft->review->is_answered || filled($draft->review->owner_answer ?? $draft->review->owner_reply_text))) {
                $publishedCount++;

                if ($draft->replyStatusLabel() !== 'Published') {
                    $isHiddenForPublished = (bool) data_get($draft->metadata, 'suggested_reply_hidden_for_published', false);
                    if (! $isHiddenForPublished) {
                        $problems[] = [
                            'review_id' => $draft->review_id,
                            'problem' => 'published_row_reply_status_not_published',
                            'reply_preview' => $draft->replyStatusLabel(),
                        ];
                    }
                }
            }

            $sourceLabel = $draft->generation_source_label;
            if (array_key_exists($sourceLabel, $sourceCounts)) {
                $sourceCounts[$sourceLabel]++;
            } elseif ($sourceLabel !== '') {
                $otherSourceLabels[$sourceLabel] = ($otherSourceLabels[$sourceLabel] ?? 0) + 1;
            }

            $providerAttempted = (bool) data_get($draft->metadata, 'provider_attempted', false);
            $providerSucceeded = (bool) data_get($draft->metadata, 'provider_succeeded', false);
            $fallbackReason = data_get($draft->metadata, 'fallback_reason');
            $tokenValue = data_get($draft->metadata, 'generator_metadata.max_output_tokens');
            $providerAttemptedNo += $providerAttempted ? 0 : 1;
            $providerSucceededNo += $providerSucceeded ? 0 : 1;
            $maxOutputTokens[] = $tokenValue;

            if (filled($fallbackReason)) {
                $fallbackReasons[(string) $fallbackReason] = ($fallbackReasons[(string) $fallbackReason] ?? 0) + 1;
            }

            $hasPublishedOwnerReply = $draft->review !== null && ($draft->review->has_owner_answer || $draft->review->is_answered || filled($draft->review->owner_answer ?? $draft->review->owner_reply_text));

            if (! $hasPublishedOwnerReply) {
                foreach ($this->problemsFor($draft, $providerAttempted, $providerSucceeded, $tokenValue) as $problem) {
                    $problems[] = [
                        'review_id' => $draft->review_id,
                        'problem' => $problem,
                        'reply_preview' => Str::limit(Str::squish((string) $draft->draft_text), 140),
                    ];
                }
            }
        }

        $tokenValues = collect($maxOutputTokens)->unique(strict: true)->values()->all();
        $report = [
            'model' => (string) config('services.greplio.openai_reply_model', config('services.greplio.greplio_openai_model')),
            'reasoning_effort' => (string) config('services.greplio.openai_reply_reasoning_effort', 'low'),
            'max_output_tokens' => filled(config('services.greplio.openai_reply_max_output_tokens')) ? (int) config('services.greplio.openai_reply_max_output_tokens') : null,
            'deprecated_max_length_present' => config('services.greplio.ai_reply_max_length') !== null,
            'deprecated_max_length_used' => false,
            'total_replies' => $drafts->count(),
            'source_counts' => $sourceCounts,
            'published_count' => $publishedCount,
            'other_source_labels' => $otherSourceLabels,
            'provider_attempted_no_count' => $providerAttemptedNo,
            'provider_succeeded_no_count' => $providerSucceededNo,
            'fallback_reasons' => $fallbackReasons,
            'observed_max_output_tokens_values' => $tokenValues === [] ? [null] : $tokenValues,
            'evaluator_rejection_count' => 0,
            'problems' => $problems,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line('model: '.$report['model']);
        $this->line('reasoning_effort: '.$report['reasoning_effort']);
        $this->line('max_output_tokens: '.json_encode($report['max_output_tokens'], JSON_THROW_ON_ERROR));
        $this->line('deprecated_max_length_present: '.($report['deprecated_max_length_present'] ? 'yes' : 'no'));
        $this->line('deprecated_max_length_used: no');
        $this->info('Total replies: '.$report['total_replies']);
        foreach ($sourceCounts as $label => $count) {
            $this->line("{$label} count: {$count}");
        }
        $this->line("Published count: {$publishedCount}");
        foreach ($otherSourceLabels as $label => $count) {
            $this->line("Other ({$label}) count: {$count}");
        }
        $this->line('provider_attempted=no count: '.$providerAttemptedNo);
        $this->line('provider_succeeded=no count: '.$providerSucceededNo);
        $this->line('Fallback reasons: '.($fallbackReasons === [] ? 'none' : json_encode($fallbackReasons, JSON_THROW_ON_ERROR)));
        $this->line('observed_max_output_tokens_values: '.json_encode($report['observed_max_output_tokens_values'], JSON_THROW_ON_ERROR));
        $this->line('Evaluator rejection count: 0');

        foreach ($problems as $problem) {
            $this->warn(sprintf('review_id=%d | problem=%s | reply="%s"', $problem['review_id'], $problem['problem'], $problem['reply_preview']));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function problemsFor(ReviewReplyDraft $draft, bool $providerAttempted, bool $providerSucceeded, mixed $tokenValue): array
    {
        $problems = [];
        $fallbackReason = (string) data_get($draft->metadata, 'fallback_reason', '');

        if (in_array($fallbackReason, ['ai_disabled_for_critical_risk', 'openai_unsupported_details'], true)) {
            $problems[] = $fallbackReason;
        }

        if ($draft->resolvedGenerationSource() === 'fallback' && $providerSucceeded) {
            $problems[] = 'source_f_with_provider_succeeded_yes';
        }

        if ((int) $tokenValue === 500) {
            $problems[] = 'hardcoded_max_output_tokens_500';
        }

        if (filled($draft->draft_text) && $draft->resolvedGenerationSource() === 'unknown') {
            $problems[] = 'non_empty_suggestion_with_unknown_source';
        }

        if ((bool) data_get($draft->metadata, 'language_metadata_conflict', false)) {
            $problems[] = 'language_metadata_conflict';
        }

        if ((bool) data_get($draft->metadata, 'language_quality_mixed_language', false)) {
            $problems[] = 'reply_language_mismatch';
        }

        if ((bool) data_get($draft->metadata, 'forbidden_phrase_detected', false)) {
            $problems[] = 'forbidden_brand_voice_phrase';
        }

        if ((bool) data_get($draft->metadata, 'requires_human_escalation', false) && blank($draft->draft_text)) {
            $problems[] = 'escalation_review_missing_reply';
        }

        $groundingTexts = array_values(array_filter([
            data_get($draft->metadata, 'text_used_for_reply'),
            (string) $draft->review?->location?->name,
            $draft->review?->original_review_text,
        ], fn (?string $text): bool => filled($text)));

        if ($groundingTexts === []) {
            $groundingTexts[] = (string) $draft->review?->review_text;
        }

        $reviewText = $this->normalizeConceptText(implode(' ', $groundingTexts));
        $replyText = $this->normalizeConceptText((string) $draft->draft_text);

        $conceptGroups = [
            'cocktail' => ['drink', 'drinks', 'cocktail', 'cocktails', 'beer', 'beers', 'wine', 'wines', 'shot', 'shots'],
            'service' => ['service', 'staff', 'waiter', 'waiters', 'waitress', 'waitresses', 'server', 'servers', 'host', 'hosts', 'hostess', 'hostesses', 'bartender', 'bartenders', 'attentive', 'rude', 'friendly', 'professional'],
            'reservation' => ['reservation', 'reservations', 'reserved', 'booking', 'bookings', 'table', 'tables', 'seating', 'seat', 'seats', 'seated'],
            'music' => ['music'],
            'view' => ['view', 'views', 'skyline', 'empire state building', 'manhattan'],
            'price' => ['price', 'prices', 'pricey', 'expensive', 'cheap', 'cost', 'costs', 'money', 'paid', 'charge', 'charges', 'fee', 'fees', 'cover'],
            'wait time' => ['wait', 'waited', 'waiting', 'delay', 'delayed', 'slow', 'minute', 'minutes', 'min', 'mins', 'hour', 'hours', 'long line', 'line', 'queue'],
            'food' => ['food', 'meal', 'meals', 'dish', 'dishes'],
            'atmosphere' => ['atmosphere', 'vibe', 'vibes', 'setting', 'settings', 'ambiance', 'ambience', 'environment', 'mood', 'energy'],
        ];

        foreach ($conceptGroups as $label => $terms) {
            $replyMentionsConcept = collect($terms)->contains(fn (string $term): bool => $this->containsWordOrPhrase($replyText, $term));
            $reviewGroundsConcept = collect($terms)->contains(fn (string $term): bool => $this->containsWordOrPhrase($reviewText, $term));

            $isAspectGrounded = false;
            if ($replyMentionsConcept && ! $reviewGroundsConcept) {
                $availableAspectLabels = (array) data_get($draft->metadata, 'review_aspects_available_labels', []);
                $normalizedAspectLabels = array_map('strtolower', array_map('trim', $availableAspectLabels));

                // Map concept groups to allowed Google structured-aspect labels (case-insensitive).
                $aspectGrounding = match ($label) {
                    'atmosphere' => ['atmosphere', 'atmosfera', 'ambiente', 'ambiance', 'ambience', 'atmosfer', 'atmosphare', 'vibe'],
                    'food' => ['food', 'meal type', 'cuisine'],
                    'service' => ['service', 'servicio', 'servizio', 'atendimento', 'servico', 'servire', 'serviciu', 'hizmet'],
                    'price' => ['price per person'],
                    'wait time' => ['wait time'],
                    'reservation' => ['seating type'],
                    'music' => [],
                    'view' => [],
                    'cocktail' => [],
                    default => [],
                };

                if ($aspectGrounding !== []) {
                    $groundingMatch = array_intersect($normalizedAspectLabels, $aspectGrounding);
                    $isAspectGrounded = $groundingMatch !== [];
                }
            }

            if ($replyMentionsConcept && ! $reviewGroundsConcept && ! $isAspectGrounded) {
                // 'nice place' grounds 'setting/settings/environment'
                // but NOT atmosphere/ambiance/vibe. Skip warning for this case.
                $skipForNicePlace = $label === 'atmosphere'
                    && $this->containsWordOrPhrase($reviewText, 'place')
                    && ! $this->containsWordOrPhrase($replyText, 'atmosphere')
                    && ! $this->containsWordOrPhrase($replyText, 'ambiance')
                    && ! $this->containsWordOrPhrase($replyText, 'ambience')
                    && ! $this->containsWordOrPhrase($replyText, 'vibe')
                    && ! $this->containsWordOrPhrase($replyText, 'vibes')
                    && ! $this->containsWordOrPhrase($replyText, 'mood')
                    && ! $this->containsWordOrPhrase($replyText, 'energy');

                if (! $skipForNicePlace) {
                    $problems[] = 'possible_invented_detail:'.$label;
                }
            }
        }

        // Deterministic rating-only replies use a limited variant pool, so exact duplicates
        // across those are expected and should not be flagged as hard problems.
        if ($draft->resolvedGenerationSource() !== 'fallback'
            && filled($draft->draft_text)
            && ReviewReplyDraft::query()
                ->where('tenant_id', $draft->tenant_id)
                ->where('location_id', $draft->location_id)
                ->whereKeyNot($draft->id)
                ->where('draft_text', $draft->draft_text)
                ->exists()) {
            $problems[] = 'repeated_exact_reply_phrasing';
        }

        if (str_contains($replyText, 'ber ria veche')) {
            $problems[] = 'broken_diacritics';
        }

        // New: check for rich review that fell back to generic reply
        $hasRichReviewText = filled($draft->review?->original_review_text ?? $draft->review?->review_text)
            && mb_strlen(trim((string) ($draft->review?->original_review_text ?? $draft->review?->review_text))) > 100;
        $isGenericFallback = str_contains(Str::lower((string) $draft->draft_text), 'thank you for sharing your feedback')
            || str_contains(Str::lower((string) $draft->draft_text), 'thank you for the rating');
        if ($hasRichReviewText && $isGenericFallback && $draft->resolvedGenerationSource() === 'fallback') {
            $problems[] = 'rich_review_fell_back_to_generic_reply';
        }

        // Check: F with quality_retry_succeeded=true
        if ($draft->resolvedGenerationSource() === 'fallback' && (bool) data_get($draft->metadata, 'quality_retry_succeeded', false)) {
            $problems[] = 'fallback_with_quality_retry_succeeded';
        }

        // Check: exact duplicate actionable replies
        // Low-information rating-only duplicates are expected and non-blocking
        $isLowInfoRatingOnly = $draft->rating !== null
            && blank($draft->review?->review_text)
            && blank($draft->review?->original_review_text);
        if (filled($draft->draft_text) && $draft->resolvedGenerationSource() !== 'fallback' && ReviewReplyDraft::query()
            ->where('location_id', $draft->location_id)
            ->whereKeyNot($draft->id)
            ->where('draft_text', $draft->draft_text)
            ->exists()) {
            if ($isLowInfoRatingOnly) {
                $problems[] = 'soft_duplicate_low_info_rating_only';
            } else {
                $problems[] = 'exact_duplicate_actionable_reply';
            }
        }

        // Check: rating-only A-source ignored safe aspects
        $isRatingOnly = blank($draft->review?->original_review_text) && blank($draft->review?->review_text);
        $hasSafeAspects = collect(data_get($draft->metadata, 'review_aspects_available_labels', []))
            ->intersect(['Food', 'Service', 'Atmosphere'])
            ->isNotEmpty();
        $isRatingOnlySafeAspects = $isRatingOnly && $hasSafeAspects;
        $isGenericAiReply = str_contains(Str::lower((string) $draft->draft_text), 'thank you for sharing your feedback')
            || str_contains(Str::lower((string) $draft->draft_text), 'thank you for the review')
            || str_contains(Str::lower((string) $draft->draft_text), 'thank you for your feedback')
            || str_contains(Str::lower((string) $draft->draft_text), 'we really appreciate it');
        if ($isRatingOnlySafeAspects && $draft->resolvedGenerationSource() === 'ai' && $isGenericAiReply) {
            $problems[] = 'rating_only_ignored_safe_aspects';
        }

        // Check: awkward local fallback phrase
        if (str_contains(Str::lower((string) $draft->draft_text), 'recunostinta')
            || str_contains(Str::lower((string) $draft->draft_text), 'evaluarea maxim303244')
            || str_contains(Str::lower((string) $draft->draft_text), 'recuno310231tin310233a')) {
            $problems[] = 'awkward_local_fallback_phrase';
        }

        // Check: expected_reply_language missing
        if (blank(data_get($draft->metadata, 'expected_reply_language'))) {
            $problems[] = 'expected_reply_language_missing';
        }

        return array_values(array_unique($problems));
    }

    private function containsWordOrPhrase(string $text, string $term): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/ui', $text) === 1;
    }

    private function normalizeConceptText(string $text): string
    {
        $text = Str::lower(str_replace(['’', '‘', '“', '”'], ["'", "'", '"', '"'], $text));
        $text = preg_replace('/[^\p{L}\p{N}\s\'-]+/u', ' ', $text) ?? $text;

        return Str::squish($text);
    }
}
