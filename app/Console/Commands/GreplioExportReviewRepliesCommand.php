<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('greplio:export-review-replies {--tenant=} {--limit=200} {--format=jsonl} {--all}')]
#[Description('Export tenant-scoped reviews and suggested replies for internal quality investigation.')]
class GreplioExportReviewRepliesCommand extends Command
{
    /**
     * @var array<int, string>
     */
    private const FIELDS = [
        'tenant_id',
        'location_id',
        'location_name',
        'location_city',
        'review_id',
        'provider_review_id',
        'reviewer_name',
        'rating',
        'review_text',
        'original_review_text',
        'text_used_for_reply',
        'text_used_for_reply_source',
        'review_language',
        'reply_language',
        'reply_language_source',
        'language_metadata_conflict',
        'provider_original_language_without_original_text',
        'provider_review_language',
        'original_review_language',
        'provider_text_was_translated',
        'reviewed_at',
        'reply_status',
        'generation_source',
        'source_display',
        'reply_source_label',
        'review_origin_label',
        'suggested_reply',
        'suggested_reply_updated_at',
        'english_suggested_reply',
        'original_language_suggested_reply',
        'review_language_code',
        'original_language_reply_available',
        'original_language_name',
        'original_language_reply_fallback_reason',
        'provider_attempted',
        'provider_succeeded',
        'provider_name',
        'model',
        'reasoning_effort',
        'max_output_tokens',
        'prompt_version',
        'fallback_reason',
        'evaluator_passed',
        'evaluator_score',
        'ai_generation_attempt_count',
        'ai_generation_repair_attempt_count',
        'accepted_attempt_number',
        'rejected_attempt_count',
        'rejected_attempt_reasons',
        'final_failure_category',
        'provider_call_succeeded',
        'provider_output_accepted',
        'attempted_provider_name',
        'attempted_model',
        'final_provider_name',
        'fallback_provider_name',
        'quality_retry_attempted',
        'quality_retry_succeeded',
        'first_provider_rejected_reason',
        'validation_failed_reason',
        'generation_trigger',
        'ai_enabled_resolved',
        'ai_enabled_source',
        'ai_disabled_reason',
        'force_used',
        'ai_setting_enabled',
        'ai_setting_source',
        'ai_attempt_allowed',
        'ai_attempt_reason',
        'google_api_calls',
        'expected_reply_language',
        'detected_reply_language',
        'language_source',
        'language_conflict_detected',
        'language_retry_attempted',
        'language_retry_succeeded',
        'local_variant_used',
        'provider_rejected_reason',
        'first_provider_rejected_reason',
        'final_selection_reason',
        'validation_failed_reason',
        'generation_attempt_count',
        'reply_language_mismatch',
        'requires_human_escalation',
        'escalation_reason',
        'quality_retry_attempted',
        'quality_retry_succeeded',
        'brand_voice_applied',
        'forbidden_phrase_detected',
        'recent_reply_history_count',
        'review_aspects_present',
        'review_aspects_available_labels',
        'review_aspects_available_values',
        'review_aspects_used',
        'review_aspects_used_labels',
        'prompt_included_review_aspects',
        'safe_review_aspects_present',
        'weak_metadata_aspects_present',
        'prompt_included_safe_review_aspects',
        'prompt_included_weak_metadata_context',
        'review_text_positive_highlights',
        'review_text_improvement_highlights',
        'prompt_included_review_text_highlights',
        'review_text_highlights_used',
        'has_google_owner_reply',
        'google_owner_reply_text',
        'google_owner_reply_updated_at',
        'is_actual_google_published',
        'suggested_reply_hidden_for_published',
        'imported_source',
        'reply_contact_email',
        'reply_contact_label',
        'offline_resolution_enabled',
        'customer_facing_suggested_reply',
        'customer_facing_reply_source',
        'created_at',
        'updated_at',
    ];

    public function handle(): int
    {
        $tenantId = $this->tenantId();

        if ($tenantId === null) {
            return self::INVALID;
        }

        $format = strtolower((string) $this->option('format'));

        if (! in_array($format, ['jsonl', 'csv'], true)) {
            $this->error('The --format option must be jsonl or csv.');

            return self::INVALID;
        }

        $limit = $this->limit();

        if ($limit === null) {
            return self::INVALID;
        }

        $relativePath = sprintf(
            'greplio/exports/tenant-%d-review-replies-%s.%s',
            $tenantId,
            now()->format('Ymd-His'),
            $format,
        );
        Storage::disk('local')->makeDirectory('greplio/exports');
        $path = Storage::disk('local')->path($relativePath);
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            $this->error('Unable to create the export file.');

            return self::FAILURE;
        }

        $counts = [
            'total' => 0,
            'actionable_generated' => 0,
            'deterministic_rating_only' => 0,
            'published' => 0,
            'published_without_local_draft' => 0,
            'raw_source_blank' => 0,
            'actionable_blank_source' => 0,
            'A' => 0,
            'F' => 0,
            'M' => 0,
            'U' => 0,
        ];

        try {
            if ($format === 'csv') {
                fputcsv($handle, self::FIELDS, escape: '');
            }

            foreach ($this->reviews($tenantId, $limit) as $review) {
                $row = $this->row($review);
                $this->writeRow($handle, $format, $row);
                $this->incrementCounts($counts, $row);
            }
        } catch (Throwable $exception) {
            fclose($handle);
            Storage::disk('local')->delete($relativePath);

            report($exception);
            $this->error('The export could not be completed.');

            return self::FAILURE;
        }

        fclose($handle);

        $this->line('Total exported: '.$counts['total']);
        $this->line('Actionable generated: '.$counts['actionable_generated']);
        $this->line('Deterministic rating-only: '.$counts['deterministic_rating_only']);
        $this->line('Published: '.$counts['published']);
        $this->line('Published without local draft: '.$counts['published_without_local_draft']);
        $this->line('Raw source blank: '.$counts['raw_source_blank']);
        $this->line('Actionable blank source: '.$counts['actionable_blank_source']);
        foreach (['A', 'F', 'M', 'U'] as $source) {
            $this->line("{$source} count: {$counts[$source]}");
        }
        $this->info('Export file: '.$path);

        return self::SUCCESS;
    }

    private function tenantId(): ?int
    {
        $tenant = (string) $this->option('tenant');

        if ($tenant === '') {
            $this->error('The --tenant option is required.');

            return null;
        }

        if (! ctype_digit($tenant) || (int) $tenant < 1 || ! Tenant::query()->whereKey((int) $tenant)->exists()) {
            $this->error('The selected tenant does not exist.');

            return null;
        }

        return (int) $tenant;
    }

    private function limit(): ?int
    {
        if ((bool) $this->option('all')) {
            return 0;
        }

        $limit = (string) $this->option('limit');

        if (! ctype_digit($limit) || (int) $limit < 1) {
            $this->error('The --limit option must be a positive integer.');

            return null;
        }

        return (int) $limit;
    }

    /**
     * @return iterable<int, Review>
     */
    private function reviews(int $tenantId, int $limit): iterable
    {
        $query = Review::query()
            ->select([
                'id', 'tenant_id', 'location_id', 'provider_slug', 'external_review_id',
                'reviewer_name', 'rating', 'review_text', 'original_review_text', 'original_language', 'displayed_review_text_language',
                'provider_review_language', 'provider_text_was_translated', 'reply_language', 'reply_language_source',
                'language_metadata_conflict', 'reviewed_at',
                'owner_reply_text', 'owner_answer', 'original_owner_answer', 'owner_replied_at', 'owner_answered_at',
                'is_answered', 'has_owner_answer', 'created_at', 'updated_at',
            ])
            ->with([
                'location' => fn ($query) => $query
                    ->select(['id', 'tenant_id', 'name', 'city'])
                    ->where('tenant_id', $tenantId),
                'replyDrafts' => fn ($query) => $query
                    ->select(['id', 'tenant_id', 'location_id', 'review_id', 'status', 'draft_text', 'generator_slug', 'requires_human_escalation', 'escalation_reason', 'metadata', 'updated_at'])
                    ->where('tenant_id', $tenantId)
                    ->with('events:id,review_reply_draft_id,event_type'),
            ])
            ->where('tenant_id', $tenantId)
            ->whereHas('location', fn (Builder $query) => $query->where('tenant_id', $tenantId))
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id');

        if ($limit > 0) {
            return $query->limit($limit)->get();
        }

        return $query->lazy(200);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Review $review): array
    {
        /** @var ReviewReplyDraft|null $draft */
        $draft = $review->replyDrafts->first();
        $metadata = $draft?->metadata ?? [];
        $ownerReplyText = $review->owner_answer ?: $review->owner_reply_text ?: $review->original_owner_answer;
        $hasOwnerReply = $review->has_owner_answer || $review->is_answered || filled($ownerReplyText);
        $generationSource = $draft?->resolvedGenerationSource();
        $textUsedForReply = filled($review->original_review_text) ? $review->original_review_text : $review->review_text;
        $textUsedForReplySource = filled($review->original_review_text) ? 'original_review_text' : 'review_text_inferred';

        return [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'location_name' => $review->location?->name,
            'location_city' => $review->location?->city,
            'review_id' => $review->id,
            'provider_review_id' => $review->external_review_id,
            'reviewer_name' => $review->reviewer_name,
            'rating' => $review->rating,
            'review_text' => $review->review_text,
            'original_review_text' => $review->original_review_text,
            'text_used_for_reply' => data_get($metadata, 'text_used_for_reply', $textUsedForReply),
            'text_used_for_reply_source' => data_get($metadata, 'reply_language_source', $textUsedForReplySource),
            'review_language' => $review->original_language,
            'reply_language' => data_get($metadata, 'reply_language', $review->reply_language),
            'reply_language_source' => data_get($metadata, 'reply_language_source', $review->reply_language_source),
            'language_metadata_conflict' => (bool) data_get($metadata, 'language_metadata_conflict', $review->language_metadata_conflict),
            'provider_original_language_without_original_text' => (bool) data_get($metadata, 'provider_original_language_without_original_text', blank($review->original_review_text) && filled($review->original_language ?: $review->provider_review_language)),
            'provider_review_language' => $review->provider_review_language,
            'original_review_language' => $review->original_language,
            'provider_text_was_translated' => $review->provider_text_was_translated,
            'reviewed_at' => $review->reviewed_at?->toISOString(),
            'reply_status' => $hasOwnerReply ? 'Published' : $draft?->status,
            'customer_facing_status' => $this->customerFacingStatus($hasOwnerReply, $draft),
            'generation_source' => $generationSource,
            'source_display' => $draft?->generation_source_label ?? '',
            'reply_source_label' => $draft === null ? '' : match ($draft->resolvedGenerationSource()) {
                'ai' => 'A.I.',
                'fallback' => filled($review->review_text) ? 'Fallback (AI failure)' : 'Rating-only template',
                'manual' => 'Manual',
                default => 'Legacy',
            },
            'review_origin_label' => match ($review->provider_slug) {
                'dataforseo', 'google-business-profile' => 'Google',
                'fake' => 'Demo',
                null, '' => 'Unknown',
                default => (string) str($review->provider_slug)->replace(['-', '_'], ' ')->headline(),
            },
            'suggested_reply' => $draft?->draft_text,
            'suggested_reply_updated_at' => $draft?->updated_at?->toISOString(),
            'english_suggested_reply' => $draft?->draft_text,
            'original_language_suggested_reply' => $draft?->original_language_reply_text,
            'review_language_code' => $draft?->review_language_code,
            'original_language_reply_available' => filled($draft?->original_language_reply_text),
            'original_language_name' => $this->languageDisplayName($draft?->review_language_code),
            'original_language_reply_fallback_reason' => data_get($metadata, 'original_language_reply_fallback_reason'),
            'provider_attempted' => (bool) data_get($metadata, 'provider_attempted', false),
            'provider_succeeded' => (bool) data_get($metadata, 'provider_succeeded', false),
            'provider_name' => data_get($metadata, 'provider', $draft?->generator_slug),
            'model' => data_get($metadata, 'model'),
            'reasoning_effort' => data_get($metadata, 'generator_metadata.reasoning_effort', data_get($metadata, 'ai_reply_settings.reasoning_effort')),
            'max_output_tokens' => data_get($metadata, 'generator_metadata.max_output_tokens'),
            'prompt_version' => data_get($metadata, 'prompt_version'),
            'fallback_reason' => data_get($metadata, 'fallback_reason'),
            'evaluator_passed' => data_get($metadata, 'evaluator_passed'),
            'evaluator_score' => data_get($metadata, 'evaluator_score'),
            'ai_generation_attempt_count' => data_get($metadata, 'ai_generation_attempt_count', 0),
            'ai_generation_repair_attempt_count' => data_get($metadata, 'ai_generation_repair_attempt_count', 0),
            'accepted_attempt_number' => data_get($metadata, 'accepted_attempt_number', 0),
            'rejected_attempt_count' => data_get($metadata, 'rejected_attempt_count', 0),
            'rejected_attempt_reasons' => data_get($metadata, 'rejected_attempt_reasons', []),
            'final_failure_category' => data_get($metadata, 'final_failure_category'),
            'provider_call_succeeded' => (bool) data_get($metadata, 'provider_call_succeeded', false),
            'provider_output_accepted' => (bool) data_get($metadata, 'provider_output_accepted', false),
            'attempted_provider_name' => data_get($metadata, 'attempted_provider_name'),
            'attempted_model' => data_get($metadata, 'attempted_model'),
            'final_provider_name' => data_get($metadata, 'provider', $draft?->generator_slug),
            'fallback_provider_name' => ! data_get($metadata, 'provider_succeeded', true) ? data_get($metadata, 'provider', 'rule_based_v1') : null,
            'quality_retry_attempted' => (bool) data_get($metadata, 'quality_retry_attempted', false),
            'quality_retry_succeeded' => (bool) data_get($metadata, 'quality_retry_succeeded', false),
            'first_provider_rejected_reason' => data_get($metadata, 'first_provider_rejected_reason'),
            'validation_failed_reason' => data_get($metadata, 'validation_failed_reason'),
            'generation_trigger' => data_get($metadata, 'generation_trigger'),
            'ai_enabled_resolved' => data_get($metadata, 'ai_enabled_resolved'),
            'ai_enabled_source' => data_get($metadata, 'ai_enabled_source'),
            'ai_disabled_reason' => data_get($metadata, 'ai_disabled_reason'),
            'force_used' => data_get($metadata, 'force_used'),
            'ai_setting_enabled' => data_get($metadata, 'ai_setting_enabled'),
            'ai_setting_source' => data_get($metadata, 'ai_setting_source'),
            'ai_attempt_allowed' => data_get($metadata, 'ai_attempt_allowed'),
            'ai_attempt_reason' => data_get($metadata, 'ai_attempt_reason'),
            'google_api_calls' => data_get($metadata, 'google_api_calls'),
            'expected_reply_language' => data_get($metadata, 'expected_reply_language'),
            'detected_reply_language' => data_get($metadata, 'detected_reply_language'),
            'language_source' => data_get($metadata, 'language_source', data_get($metadata, 'reply_language_source')),
            'language_conflict_detected' => (bool) data_get($metadata, 'language_conflict_detected', false),
            'language_retry_attempted' => (bool) data_get($metadata, 'language_retry_attempted', false),
            'language_retry_succeeded' => (bool) data_get($metadata, 'language_retry_succeeded', false),
            'local_variant_used' => (bool) data_get($metadata, 'local_variant_used', false),
            'provider_rejected_reason' => data_get($metadata, 'provider_rejected_reason'),
            'first_provider_rejected_reason' => data_get($metadata, 'first_provider_rejected_reason'),
            'final_selection_reason' => data_get($metadata, 'final_selection_reason'),
            'validation_failed_reason' => data_get($metadata, 'validation_failed_reason'),
            'generation_attempt_count' => data_get($metadata, 'generation_attempt_count', data_get($metadata, 'generator_metadata.attempts')),
            'reply_language_mismatch' => (bool) data_get($metadata, 'language_quality_mixed_language', false),
            'requires_human_escalation' => (bool) ($draft?->requires_human_escalation ?? data_get($metadata, 'requires_human_escalation', false)),
            'escalation_reason' => $draft?->escalation_reason ?? data_get($metadata, 'escalation_reason'),
            'quality_retry_attempted' => (bool) data_get($metadata, 'quality_retry_attempted', false),
            'quality_retry_succeeded' => (bool) data_get($metadata, 'quality_retry_succeeded', false),
            'brand_voice_applied' => (bool) data_get($metadata, 'brand_voice_applied', false),
            'forbidden_phrase_detected' => (bool) data_get($metadata, 'forbidden_phrase_detected', false),
            'recent_reply_history_count' => (int) data_get($metadata, 'recent_reply_history_count', 0),
            'review_aspects_present' => (bool) data_get($metadata, 'review_aspects_present', false),
            'review_text_positive_highlights' => data_get($metadata, 'review_text_positive_highlights', []),
            'review_text_improvement_highlights' => data_get($metadata, 'review_text_improvement_highlights', []),
            'prompt_included_review_text_highlights' => (bool) data_get($metadata, 'prompt_included_review_text_highlights', false),
            'review_text_highlights_used' => (bool) data_get($metadata, 'review_text_highlights_used', false),
            'review_aspects_available_labels' => data_get($metadata, 'review_aspects_available_labels', []),
            'review_aspects_available_values' => data_get($metadata, 'review_aspects_available_values', []),
            'review_aspects_used' => (bool) data_get($metadata, 'review_aspects_used', false),
            'review_aspects_used_labels' => data_get($metadata, 'review_aspects_used_labels', []),
            'prompt_included_review_aspects' => (bool) data_get($metadata, 'prompt_included_review_aspects', false),
            'safe_review_aspects_present' => (bool) data_get($metadata, 'safe_review_aspects_present'),
            'weak_metadata_aspects_present' => (bool) data_get($metadata, 'weak_metadata_aspects_present'),
            'prompt_included_safe_review_aspects' => (bool) data_get($metadata, 'prompt_included_safe_review_aspects'),
            'prompt_included_weak_metadata_context' => (bool) data_get($metadata, 'prompt_included_weak_metadata_context'),
            'has_google_owner_reply' => $hasOwnerReply,
            'google_owner_reply_text' => $ownerReplyText,
            'google_owner_reply_updated_at' => ($review->owner_answered_at ?: $review->owner_replied_at)?->toISOString(),
            'is_actual_google_published' => $hasOwnerReply,
            'suggested_reply_hidden_for_published' => $hasOwnerReply,
            'imported_source' => data_get($metadata, 'import_source', $review->provider_slug),
            'reply_contact_email' => data_get($metadata, 'ai_reply_settings.reply_contact_email'),
            'reply_contact_label' => data_get($metadata, 'ai_reply_settings.reply_contact_label'),
            'offline_resolution_enabled' => (bool) data_get($metadata, 'ai_reply_settings.offline_resolution_enabled', true),
            'customer_facing_suggested_reply' => $draft?->customerFacingSuggestedReply(),
            'customer_facing_reply_source' => $draft?->customerFacingStatusLabel(),
            'is_actionable_reply' => ! $hasOwnerReply,
            'suggested_reply_ready_for_posting' => ! $hasOwnerReply && $draft !== null && in_array($draft->status, ['pending_review', 'needs_approval', 'approved', 'draft'], true),
            'suggested_reply_visible_for_quality_review' => $draft !== null,
            'created_at' => $review->created_at?->toISOString(),
            'updated_at' => $review->updated_at?->toISOString(),
        ];
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $row
     */
    private function writeRow($handle, string $format, array $row): void
    {
        if ($format === 'csv') {
            $values = array_map(
                fn (mixed $value): mixed => match (true) {
                    is_bool($value) => $value ? 'true' : 'false',
                    is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    default => $value,
                },
                array_values($row),
            );
            fputcsv($handle, $values, escape: '');

            return;
        }

        fwrite($handle, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, mixed>  $row
     */
    private function incrementCounts(array &$counts, array $row): void
    {
        $counts['total']++;
        $isPublished = ($row['reply_status'] ?? '') === 'Published' || (bool) ($row['is_actual_google_published'] ?? false);
        $source = (string) ($row['source_display'] ?? '');
        $isDeterministicRatingOnly = str_contains((string) ($row['final_selection_reason'] ?? ''), 'deterministic_rating_only');

        if ($isPublished) {
            $counts['published']++;
            if ($source === '') {
                $counts['published_without_local_draft']++;
            }
        }

        if ($isDeterministicRatingOnly) {
            $counts['deterministic_rating_only']++;
        }

        if ($source === '') {
            $counts['raw_source_blank']++;
            if (! $isPublished) {
                $counts['actionable_blank_source']++;
            }
        }

        if (! $isPublished && in_array($source, ['A', 'F', 'M', 'U'], true)) {
            $counts['actionable_generated']++;
        }

        if (in_array($source, ['A', 'F', 'M', 'U'], true)) {
            $counts[$source]++;
        }
    }

    private function customerFacingStatus(bool $hasOwnerReply, ?ReviewReplyDraft $draft): string
    {
        if ($hasOwnerReply) {
            return 'published_on_google';
        }

        $internal = $draft?->status ?? 'unknown';

        return match ($internal) {
            'needs_approval' => 'draft_pending_review',
            'pending_review' => 'draft_pending_review',
            'approved' => 'draft_approved_not_published',
            'rejected' => 'draft_rejected',
            default => $internal,
        };
    }

    /** @param  array<string, mixed>  $metadata */
    /** @param  array<string, mixed>  $metadata */
    private function aspectProvenance(Review $review, array $metadata): string
    {
        $hasText = filled($review->review_text) || filled($review->original_review_text);

        if ($hasText) {
            return 'review_text';
        }

        // No visible text: check aspects
        $aspectsUsed = $metadata['review_aspects_used_labels'] ?? $metadata['review_aspects_available_labels'] ?? [];
        $hasSemanticAspects = false;
        $hasNonsemanticAspects = false;

        $semanticCategories = ['Food', 'Service', 'Atmosphere', 'Value', 'Cleanliness', 'Beverages', 'Drinks'];
        $nonsemanticCategories = ['Meal type', 'Price', 'Noise', 'Group size', 'Wait time', 'Occasion'];

        foreach ((array) $aspectsUsed as $label) {
            if (in_array($label, $semanticCategories, true)) {
                $hasSemanticAspects = true;
            } elseif (in_array($label, $nonsemanticCategories, true)) {
                $hasNonsemanticAspects = true;
            }
        }

        if ($hasSemanticAspects) {
            return 'aspects_only';
        }

        if ($hasNonsemanticAspects) {
            return 'rating_only_with_nonsemantic_aspects';
        }

        // No aspects at all
        $hasAnyAspects = (bool) ($metadata['review_aspects_present'] ?? false);

        return $hasAnyAspects ? 'unknown' : 'rating_only_no_aspects';
    }

    private function languageDisplayName(?string $code): ?string
    {
        if ($code === null || $code === 'en') {
            return null;
        }

        $names = [
            'ro' => 'Română',
            'es' => 'Español',
            'fr' => 'Français',
            'de' => 'Deutsch',
            'it' => 'Italiano',
            'pt' => 'Português',
            'nl' => 'Nederlands',
            'pl' => 'Polski',
            'tr' => 'Türkçe',
            'el' => 'Ελληνικά',
            'ja' => '日本語',
            'ko' => '한국어',
            'zh' => '中文',
            'ar' => 'العربية',
        ];

        return $names[$code] ?? strtoupper($code);
    }
}
