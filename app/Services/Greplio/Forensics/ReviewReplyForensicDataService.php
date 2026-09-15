<?php

namespace App\Services\Greplio\Forensics;

use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Step 25A.2 — read-only database truth for the review reply forensic audit.
 *
 * Nothing in this service writes to the database. It resolves the target
 * user/tenant, then loads every review of the tenant with the reply, risk,
 * reportability, analysis and event evidence needed to reconstruct what
 * Greplio actually produced.
 */
final class ReviewReplyForensicDataService
{
    public function userByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    public function tenantByUuid(string $uuid): ?Tenant
    {
        return Tenant::query()->where('uuid', $uuid)->first();
    }

    /**
     * @return array<int, array{role: string, tenant_role: bool, role_tenant_id: ?int}>
     */
    public function tenantRoles(int $tenantId, int $userId): array
    {
        $tenantUserId = DB::table('tenant_user')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->value('id');

        if ($tenantUserId === null) {
            return [];
        }

        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', 'App\\Models\\TenantUser')
            ->where('model_has_roles.model_id', $tenantUserId)
            ->get(['roles.name as role', 'roles.is_tenant_role as tenant_role', 'roles.tenant_id as role_tenant_id'])
            ->map(fn (object $row): array => [
                'role' => (string) $row->role,
                'tenant_role' => (bool) $row->tenant_role,
                'role_tenant_id' => $row->role_tenant_id === null ? null : (int) $row->role_tenant_id,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function locationAccess(int $tenantId, int $userId): array
    {
        return DB::table('location_user_assignments')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    /**
     * Latest verified Google profile categories per location, used as
     * category/services context for the vNext generator.
     *
     * @return array<int, array{primary: ?string, additional: array<int, string>}>
     */
    /**
     * Canonical verified profile context per location (name, address, phone,
     * website, categories) — the trust reference for reply context.
     *
     * @return array<int, array<string, mixed>>
     */
    public function profileContextByLocation(int $tenantId): array
    {
        $rows = DB::table('business_profile_snapshots')
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get(['location_id', 'business_name', 'address', 'phone', 'website', 'primary_category', 'additional_categories']);

        $context = [];

        foreach ($rows as $row) {
            $additional = json_decode((string) $row->additional_categories, true);
            $context[(int) $row->location_id] = [
                'business_name' => $row->business_name,
                'address' => $row->address,
                'phone' => $row->phone,
                'website' => $row->website,
                'primary_category' => $row->primary_category,
                'additional_categories' => is_array($additional)
                    ? array_values(array_filter(array_map(
                        fn ($value): string => is_string($value) ? trim($value) : '',
                        $additional,
                    )))
                    : [],
            ];
        }

        return $context;
    }

    public function profileCategoriesByLocation(int $tenantId): array
    {
        $rows = DB::table('business_profile_snapshots')
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get(['location_id', 'primary_category', 'additional_categories']);

        $categories = [];

        foreach ($rows as $row) {
            $additional = json_decode((string) $row->additional_categories, true);
            $categories[(int) $row->location_id] = [
                'primary' => filled($row->primary_category) ? (string) $row->primary_category : null,
                'additional' => is_array($additional)
                    ? array_values(array_filter(array_map(
                        fn ($value): string => is_string($value) ? trim($value) : '',
                        $additional,
                    )))
                    : [],
            ];
        }

        return $categories;
    }

    public function locations(int $tenantId): array
    {
        return Location::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'city', 'state', 'country', 'phone', 'website_url'])
            ->map(fn (Location $location): array => [
                'id' => $location->id,
                'uuid' => $location->uuid,
                'name' => $location->name,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
                'phone' => $location->phone,
                'website_url' => $location->website_url,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function aiReplySettings(int $tenantId): array
    {
        return DB::table('ai_reply_settings')
            ->where('tenant_id', $tenantId)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'location_id' => $row->location_id === null ? null : (int) $row->location_id,
                'enabled' => (bool) $row->enabled,
                'provider' => $row->provider,
                'model' => $row->model,
                'prompt_version' => $row->prompt_version,
                'seo_mode' => $row->seo_mode,
                'tone' => $row->tone,
                'approval_mode' => $row->approval_mode,
                'has_reply_contact_email' => filled($row->reply_contact_email),
                'has_reply_contact_phone' => filled($row->reply_contact_phone),
                'reply_contact_label' => $row->reply_contact_label,
                'reply_contact_email' => $row->reply_contact_email,
                'reply_contact_phone' => $row->reply_contact_phone,
                'offline_resolution_enabled' => (bool) $row->offline_resolution_enabled,
                'approved_phrases' => json_decode((string) $row->approved_phrases, true) ?: [],
                'forbidden_phrases' => json_decode((string) $row->forbidden_phrases, true) ?: [],
            ])
            ->all();
    }

    /**
     * Every review of the tenant with its reply, risk, reportability and
     * analysis evidence.
     *
     * @return array<int, array<string, mixed>>
     */
    public function reviews(int $tenantId): array
    {
        $reviews = Review::query()
            ->where('tenant_id', $tenantId)
            ->with([
                'location:id,uuid,name,city,state,country',
                'latestAnalysisResult',
                'latestReportabilityAnalysis',
                'latestOpenRiskAlert',
                'replyDrafts' => fn ($query) => $query->orderByDesc('id')->withCount('events'),
            ])
            ->orderBy('id')
            ->get();

        return $reviews
            ->map(function (Review $review): array {
                $draft = $review->replyDrafts->first();
                $metadata = $this->draftMetadata($draft);

                return [
                    'review_id' => $review->id,
                    'external_review_id' => $review->external_review_id,
                    'provider_slug' => $review->provider_slug,
                    'source' => $review->source,
                    'source_location_id' => $review->source_location_id,
                    'review_url' => $review->review_url,
                    'location' => $this->locationSummary($review->location),
                    'reviewer_name' => $review->reviewer_name,
                    'rating' => $review->rating === null ? null : (int) $review->rating,
                    'rating_max' => (int) $review->rating_max,
                    'review_text' => $review->review_text,
                    'original_review_text' => $review->original_review_text,
                    'original_language' => $review->original_language,
                    'displayed_review_text_language' => $review->displayed_review_text_language,
                    'provider_review_language' => $review->provider_review_language,
                    'language_metadata_conflict' => $review->language_metadata_conflict === null ? null : (bool) $review->language_metadata_conflict,
                    'reply_language' => $review->reply_language,
                    'reviewed_at' => optional($review->reviewed_at)->toDateTimeString(),
                    'source_synced_at' => optional($review->source_synced_at)->toDateTimeString(),
                    'owner_reply_text' => $review->owner_reply_text,
                    'owner_answer' => $review->owner_answer,
                    'owner_replied_at' => optional($review->owner_replied_at)->toDateTimeString(),
                    'is_answered' => (bool) $review->is_answered,
                    'has_owner_answer' => (bool) $review->has_owner_answer,
                    'images_count' => (int) $review->images_count,
                    'local_guide' => $review->local_guide === null ? null : (bool) $review->local_guide,
                    'risk' => $this->riskSummary($review->latestOpenRiskAlert),
                    'reportability' => $this->reportabilitySummary($review->latestReportabilityAnalysis),
                    'analysis' => $this->analysisSummary($review->latestAnalysisResult),
                    'draft' => $draft === null ? null : $this->draftSummary($draft, $metadata),
                    'draft_history' => $review->replyDrafts
                        ->map(fn ($item): array => $this->draftHistoryRow($item))
                        ->all(),
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<string, mixed>
     */
    public function counts(array $reviews): array
    {
        $byLocation = [];
        $byRating = [];
        $withDraft = 0;
        $withApproved = 0;
        $withPublished = 0;
        $withNoReply = 0;
        $ratingOnly = 0;
        $risk = 0;
        $reportability = 0;

        foreach ($reviews as $review) {
            $locationId = (string) data_get($review, 'location.id');
            $byLocation[$locationId] = ($byLocation[$locationId] ?? 0) + 1;

            $rating = (string) ($review['rating'] ?? 'null');
            $byRating[$rating] = ($byRating[$rating] ?? 0) + 1;

            if (blank($review['review_text'] ?? null)) {
                $ratingOnly++;
            }

            $draft = $review['draft'] ?? null;

            if ($draft !== null) {
                $withDraft++;

                if (filled($draft['approved_at'] ?? null)) {
                    $withApproved++;
                }

                if (filled($draft['published_at'] ?? null)) {
                    $withPublished++;
                }
            } else {
                $withNoReply++;
            }

            if (filled(data_get($review, 'risk.risk_level'))) {
                $risk++;
            }

            if (filled(data_get($review, 'reportability.status'))) {
                $reportability++;
            }
        }

        ksort($byRating);

        return [
            'total_reviews' => count($reviews),
            'by_location' => $byLocation,
            'by_rating' => $byRating,
            'rating_only' => $ratingOnly,
            'with_suggested_reply' => $withDraft,
            'with_approved_reply' => $withApproved,
            'with_published_reply' => $withPublished,
            'with_no_reply' => $withNoReply,
            'risk_reviews' => $risk,
            'reportability_reviews' => $reportability,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function locationSummary(mixed $location): array
    {
        if ($location === null) {
            return ['id' => null, 'uuid' => null, 'name' => null, 'city' => null, 'state' => null, 'country' => null];
        }

        return [
            'id' => $location->id ?? null,
            'uuid' => $location->uuid ?? null,
            'name' => $location->name ?? null,
            'city' => $location->city ?? null,
            'state' => $location->state ?? null,
            'country' => $location->country ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function draftMetadata(mixed $draft): array
    {
        $metadata = $draft?->metadata;

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function draftHistoryRow(mixed $draft): array
    {
        return [
            'draft_id' => $draft->id ?? null,
            'status' => $draft->status ?? null,
            'source' => $draft->source ?? null,
            'provider' => data_get($draft?->metadata, 'provider'),
            'model' => data_get($draft?->metadata, 'model'),
            'prompt_version' => data_get($draft?->metadata, 'prompt_version'),
            'created_at' => optional($draft?->created_at)->toDateTimeString(),
            'published_at' => optional($draft?->published_at)->toDateTimeString(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function riskSummary(mixed $alert): ?array
    {
        if ($alert === null) {
            return null;
        }

        return [
            'alert_id' => $alert->id,
            'status' => $alert->status,
            'severity' => $alert->severity,
            'risk_level' => $alert->risk_level,
            'risk_score' => $alert->risk_score,
            'sentiment' => $alert->sentiment,
            'category' => $alert->category,
            'complaint_categories' => $alert->complaint_categories,
            'recommended_action' => $alert->recommended_action,
            'detected_at' => optional($alert->detected_at)->toDateTimeString(),
            'resolved_at' => optional($alert->resolved_at)->toDateTimeString(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reportabilitySummary(mixed $analysis): ?array
    {
        if ($analysis === null) {
            return null;
        }

        return [
            'analysis_id' => $analysis->id,
            'status' => $analysis->status,
            'recommended_policy_category' => $analysis->recommended_policy_category,
            'confidence_level' => $analysis->confidence_level,
            'confidence_score' => $analysis->confidence_score,
            'matched_signals' => $analysis->matched_signals,
            'missing_evidence' => $analysis->missing_evidence,
            'created_at' => optional($analysis->created_at)->toDateTimeString(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function analysisSummary(mixed $analysis): ?array
    {
        if ($analysis === null) {
            return null;
        }

        return [
            'analysis_id' => $analysis->id,
            'sentiment' => $analysis->sentiment ?? null,
            'risk_level' => $analysis->risk_level ?? null,
            'recommended_action' => $analysis->recommended_action ?? null,
            'topics' => $analysis->topics ?? null,
            'complaint_categories' => $analysis->complaint_categories ?? null,
            'analysis_version' => $analysis->analysis_version ?? null,
            'created_at' => optional($analysis->created_at)->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function draftSummary(mixed $draft, array $metadata): array
    {
        return [
            'draft_id' => $draft->id,
            'status' => $draft->status,
            'source' => $draft->source,
            'generator_slug' => $draft->generator_slug,
            'draft_text' => $draft->draft_text,
            'original_language_reply_text' => $draft->original_language_reply_text,
            'review_language_code' => $draft->review_language_code,
            'risk_level' => $draft->risk_level,
            'sentiment' => $draft->sentiment,
            'reply_strategy' => $draft->reply_strategy,
            'requires_approval' => (bool) $draft->requires_approval,
            'requires_human_escalation' => (bool) $draft->requires_human_escalation,
            'created_at' => optional($draft->created_at)->toDateTimeString(),
            'updated_at' => optional($draft->updated_at)->toDateTimeString(),
            'approved_at' => optional($draft->approved_at)->toDateTimeString(),
            'approved_by_user_id' => $draft->approved_by_user_id,
            'rejected_at' => optional($draft->rejected_at)->toDateTimeString(),
            'publish_status' => $draft->publish_status,
            'published_at' => optional($draft->published_at)->toDateTimeString(),
            'external_publish_reference' => $draft->external_publish_reference,
            'events_count' => $draft->events_count ?? null,
            'provider' => data_get($metadata, 'provider'),
            'attempted_provider_name' => data_get($metadata, 'attempted_provider_name'),
            'model' => data_get($metadata, 'model'),
            'attempted_model' => data_get($metadata, 'attempted_model'),
            'prompt_version' => data_get($metadata, 'prompt_version'),
            'ai_attempted' => data_get($metadata, 'ai_attempted'),
            'provider_attempted' => data_get($metadata, 'provider_attempted'),
            'provider_succeeded' => data_get($metadata, 'provider_succeeded'),
            'ai_failed' => data_get($metadata, 'ai_failed'),
            'fallback_used' => data_get($metadata, 'fallback_used'),
            'fallback_reason' => data_get($metadata, 'fallback_reason'),
            'generation_source' => data_get($metadata, 'generation_source'),
            'generation_trigger' => data_get($metadata, 'generation_trigger'),
            'manually_edited' => (bool) data_get($metadata, 'manually_edited', false),
            /*
             * Step 25C — provenance of the production review-reply intelligence
             * engine (engine/version, provider, model, relationship goal, CTA
             * strategy, attempts, READY/REVISE decisions, context warnings).
             * Additive: packages built before this step simply have no value.
             */
            'review_reply_intelligence' => data_get($metadata, 'review_reply_intelligence'),
            'engine' => data_get($metadata, 'review_reply_intelligence.engine'),
            'ai_generation_attempt_count' => data_get($metadata, 'ai_generation_attempt_count'),
            'ai_generation_repair_attempt_count' => data_get($metadata, 'ai_generation_repair_attempt_count'),
            'quality_retry_attempted' => data_get($metadata, 'quality_retry_attempted'),
            'quality_retry_succeeded' => data_get($metadata, 'quality_retry_succeeded'),
            'quality_retry_used' => data_get($metadata, 'quality_retry_used'),
            'rejected_attempt_count' => data_get($metadata, 'rejected_attempt_count'),
            'accepted_attempt_number' => data_get($metadata, 'accepted_attempt_number'),
            'rejected_attempt_reasons' => data_get($metadata, 'rejected_attempt_reasons'),
            'provider_rejected_reason' => data_get($metadata, 'provider_rejected_reason'),
            'validation_failed_reason' => data_get($metadata, 'validation_failed_reason'),
            'forbidden_phrase_detected' => data_get($metadata, 'forbidden_phrase_detected'),
            'evaluator_score' => data_get($metadata, 'evaluator_score'),
            'evaluator_passed' => data_get($metadata, 'evaluator_passed'),
            'evaluator_warnings' => data_get($metadata, 'evaluator_warnings'),
            'evaluator_hard_failures' => data_get($metadata, 'evaluator_hard_failures'),
            'unsupported_terms' => data_get($metadata, 'unsupported_terms'),
            'soft_unsupported_terms' => data_get($metadata, 'soft_unsupported_terms'),
            'seo_terms_used' => data_get($metadata, 'seo_terms_used'),
            'review_aspects_used' => data_get($metadata, 'review_aspects_used'),
            'review_text_highlights_used' => data_get($metadata, 'review_text_highlights_used'),
            'brand_voice_applied' => data_get($metadata, 'brand_voice_applied'),
            'brand_voice_tone' => data_get($metadata, 'brand_voice_tone'),
            'safety_flags' => data_get($metadata, 'safety_flags'),
            'safety_rules' => data_get($metadata, 'safety_rules'),
            'escalation_reason' => data_get($metadata, 'escalation_reason') ?? $draft->escalation_reason,
            'recent_reply_history_count' => data_get($metadata, 'recent_reply_history_count'),
            'language_quality_retry_used' => data_get($metadata, 'language_quality_retry_used'),
            'language_quality_corrections' => data_get($metadata, 'language_quality_corrections'),
            'final_failure_category' => data_get($metadata, 'final_failure_category'),
            'openai_status' => data_get($metadata, 'openai_status'),
            'openai_error_type' => data_get($metadata, 'openai_error_type'),
        ];
    }
}
