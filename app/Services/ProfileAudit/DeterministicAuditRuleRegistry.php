<?php

namespace App\Services\ProfileAudit;

/**
 * Versioned catalogue of deterministic audit rules.
 *
 * Each rule is a typed, data-only definition. Rules never contain executable
 * code: evaluation is performed exclusively by the bounded evaluators in
 * {@see DeterministicAuditEvaluator}. New evaluator logic therefore requires a
 * normal code review and deployment rather than a stored string that could be
 * interpreted at runtime.
 */
class DeterministicAuditRuleRegistry
{
    private const RESEARCH_REVIEW_DATE = '2026-12-09';

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return collect($this->rules())->keyBy('id')->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(string $id): ?array
    {
        return $this->definitions()[$id] ?? null;
    }

    public function version(): string
    {
        return (string) config('profile_audit.rules_version', '2026.12.09.1');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rules(): array
    {
        return [
            // -----------------------------------------------------------------
            // Business identity
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_business_name_missing',
                featureKey: 'business_understanding',
                description: 'Public listing has no business name.',
                evaluator: 'empty',
                path: 'public.business_name',
                operator: 'is',
                threshold: 'empty',
                severity: 'critical',
                classification: 'confirmed_technical_defect',
                customerMessage: 'The public listing does not show a business name.',
                actionKey: 'confirm_business_name',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_primary_category_missing',
                featureKey: 'profile_optimization',
                description: 'Public listing has no primary category.',
                evaluator: 'empty',
                path: 'public.category',
                operator: 'is',
                threshold: 'empty',
                severity: 'critical',
                classification: 'official_google_requirement',
                customerMessage: 'The public listing does not show a primary category.',
                actionKey: 'confirm_primary_category',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_primary_category_conflict',
                featureKey: 'profile_optimization',
                description: 'Authorized primary category conflicts with the public listing category.',
                evaluator: 'field_change',
                currentPath: 'authorized.primary_category',
                previousPath: 'public.category',
                operator: 'changed',
                threshold: null,
                severity: 'high',
                classification: 'contradictory',
                customerMessage: 'The category on your Google profile differs from the publicly visible category.',
                actionKey: 'confirm_primary_category',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_address_missing',
                featureKey: 'business_understanding',
                description: 'Public listing has no address.',
                evaluator: 'empty',
                path: 'public.address',
                operator: 'is',
                threshold: 'empty',
                severity: 'high',
                classification: 'confirmed_technical_defect',
                customerMessage: 'The public listing does not show an address.',
                actionKey: 'confirm_address',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_phone_missing',
                featureKey: 'profile_optimization',
                description: 'Public listing has no phone number.',
                evaluator: 'empty',
                path: 'public.phone',
                operator: 'is',
                threshold: 'empty',
                severity: 'high',
                classification: 'greplio_best_practice',
                customerMessage: 'The public listing does not show a phone number.',
                actionKey: 'confirm_primary_phone',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Profile completeness and content
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_description_missing',
                featureKey: 'profile_optimization',
                description: 'Public listing has no business description.',
                evaluator: 'empty',
                path: 'public.description',
                operator: 'is',
                threshold: 'empty',
                severity: 'medium',
                classification: 'greplio_best_practice',
                customerMessage: 'The public listing does not show a business description.',
                actionKey: 'confirm_business_description',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_description_too_long',
                featureKey: 'profile_optimization',
                description: 'Public description exceeds Google guidance.',
                evaluator: 'numeric_compare',
                path: 'public.description_length',
                operator: '>',
                threshold: 750,
                severity: 'medium',
                classification: 'official_google_recommendation',
                customerMessage: 'The description is longer than Google recommends.',
                actionKey: 'confirm_business_description',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_website_missing',
                featureKey: 'profile_optimization',
                description: 'Public listing has no website.',
                evaluator: 'empty',
                path: 'public.website',
                operator: 'is',
                threshold: 'empty',
                severity: 'high',
                classification: 'greplio_best_practice',
                customerMessage: 'The public listing does not show a website.',
                actionKey: 'confirm_website',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_website_authorized_conflict',
                featureKey: 'profile_optimization',
                description: 'Public website conflicts with the authorized website.',
                evaluator: 'field_change',
                currentPath: 'authorized.website',
                previousPath: 'public.website',
                operator: 'changed',
                threshold: null,
                severity: 'high',
                classification: 'contradictory',
                customerMessage: 'The website shown publicly differs from the website on your Google profile.',
                actionKey: 'confirm_website',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Categories
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_duplicate_category_ids',
                featureKey: 'category_intelligence',
                description: 'Duplicate category identifiers detected.',
                evaluator: 'duplicates',
                path: 'public.category_ids',
                operator: 'has_duplicates',
                threshold: null,
                severity: 'medium',
                classification: 'data_quality_issue',
                customerMessage: 'The category data contains a duplicate entry.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),
            $this->rule(
                id: 'public_additional_categories_missing',
                featureKey: 'category_intelligence',
                description: 'No additional categories are visible publicly.',
                evaluator: 'count_compare',
                path: 'public.additional_categories',
                operator: '==',
                threshold: 0,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'No additional categories are visible on the public listing.',
                actionKey: 'confirm_secondary_categories',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Services and products
            // -----------------------------------------------------------------
            $this->rule(
                id: 'authorized_services_explicit_empty',
                featureKey: 'service_intelligence',
                description: 'Authorized service list is explicitly empty.',
                evaluator: 'empty',
                path: 'authorized.service_items',
                operator: 'is',
                threshold: 'empty',
                severity: 'medium',
                classification: 'competitive_opportunity',
                customerMessage: 'No structured services are set on the Google profile.',
                actionKey: 'confirm_services',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'authorized_service_descriptions_missing',
                featureKey: 'service_intelligence',
                description: 'Services are set but none have descriptions.',
                evaluator: 'count_compare',
                path: 'authorized.service_descriptions',
                operator: '==',
                threshold: 0,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'Services are set but do not have descriptions.',
                actionKey: 'confirm_service_descriptions',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Attributes and accessibility
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_wheelchair_attribute_unset',
                featureKey: 'profile_optimization',
                description: 'Wheelchair-accessible entrance attribute is unset.',
                evaluator: 'empty',
                path: 'public.wheelchair_accessible',
                operator: 'is',
                threshold: 'empty',
                severity: 'medium',
                classification: 'needs_owner_confirmation',
                customerMessage: 'We cannot tell from public data whether the entrance is wheelchair accessible.',
                actionKey: 'confirm_attribute',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_applicable_attributes_unset',
                featureKey: 'profile_optimization',
                description: 'Applicable attributes are not set publicly.',
                evaluator: 'count_compare',
                path: 'public.available_attributes',
                operator: '==',
                threshold: 0,
                severity: 'low',
                classification: 'needs_owner_confirmation',
                customerMessage: 'Relevant attributes are not set publicly.',
                actionKey: 'confirm_attribute',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Opening hours
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_hours_missing',
                featureKey: 'profile_optimization',
                description: 'Public listing has no opening hours.',
                evaluator: 'empty',
                path: 'public.work_hours',
                operator: 'is',
                threshold: 'empty',
                severity: 'medium',
                classification: 'greplio_best_practice',
                customerMessage: 'The public listing does not show opening hours.',
                actionKey: 'confirm_opening_hours',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'authorized_hours_public_conflict',
                featureKey: 'profile_optimization',
                description: 'Authorized hours conflict with public hours.',
                evaluator: 'field_change',
                currentPath: 'authorized.regular_hours',
                previousPath: 'public.work_hours',
                operator: 'changed',
                threshold: null,
                severity: 'medium',
                classification: 'contradictory',
                customerMessage: 'Opening hours on your Google profile differ from the publicly visible hours.',
                actionKey: 'confirm_opening_hours',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_hours_all_day_every_day',
                featureKey: 'profile_optimization',
                description: 'Hours are shown as open 24 hours every day.',
                evaluator: 'boolean',
                path: 'public.hours_all_day_every_day',
                operator: 'is',
                threshold: true,
                severity: 'high',
                classification: 'needs_owner_confirmation',
                customerMessage: 'Every day is shown as open for 24 hours; this unusual schedule should be confirmed.',
                actionKey: 'confirm_opening_hours',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Photos and media
            // -----------------------------------------------------------------
            $this->rule(
                id: 'public_photo_count_zero',
                featureKey: 'photography_intelligence',
                description: 'Public photo count is explicitly zero.',
                evaluator: 'numeric_compare',
                path: 'public.total_photos',
                operator: '==',
                threshold: 0,
                severity: 'medium',
                classification: 'greplio_best_practice',
                customerMessage: 'No photos are visible on the public listing.',
                actionKey: 'upload_business_photo',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_photo_count_limited',
                featureKey: 'photography_intelligence',
                description: 'Public photo count is limited.',
                evaluator: 'numeric_compare',
                path: 'public.total_photos',
                operator: '<=',
                threshold: 10,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'Few photos are visible on the public listing.',
                actionKey: 'upload_business_photo',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'public_logo_not_observed',
                featureKey: 'photography_intelligence',
                description: 'No logo is observed on the public listing.',
                evaluator: 'empty',
                path: 'public.logo',
                operator: 'is',
                threshold: 'empty',
                severity: 'low',
                classification: 'greplio_best_practice',
                customerMessage: 'No logo is visible on the public listing.',
                actionKey: 'upload_logo',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Google posts
            // -----------------------------------------------------------------
            $this->rule(
                id: 'posts_none_returned',
                featureKey: 'content_intelligence',
                description: 'No public posts were returned.',
                evaluator: 'count_compare',
                path: 'posts',
                operator: '==',
                threshold: 0,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'No recent posts are visible on the public listing.',
                actionKey: 'draft_google_post',
                requiresOwnerApproval: true,
                missingIsInsufficient: true,
            ),
            $this->rule(
                id: 'posts_latest_older_than_threshold',
                featureKey: 'content_intelligence',
                description: 'Latest observed post is older than the freshness threshold.',
                evaluator: 'newest_age_days',
                path: 'posts',
                timestampField: 'timestamp',
                operator: '>',
                threshold: 90,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'The most recent visible post is older than 90 days.',
                actionKey: 'draft_google_post',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'posts_duplicate_text',
                featureKey: 'content_intelligence',
                description: 'Repeated post text detected in the sampled posts.',
                evaluator: 'duplicates',
                path: 'posts',
                dedupeField: 'post_text',
                operator: 'has_duplicates',
                threshold: null,
                severity: 'low',
                classification: 'data_quality_issue',
                customerMessage: 'Some visible posts repeat the same text.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),

            // -----------------------------------------------------------------
            // Reviews and reputation
            // -----------------------------------------------------------------
            $this->rule(
                id: 'reviews_count_zero',
                featureKey: 'reputation_intelligence',
                description: 'Review count is explicitly zero.',
                evaluator: 'numeric_compare',
                path: 'public.rating.votes_count',
                operator: '==',
                threshold: 0,
                severity: 'medium',
                classification: 'competitive_opportunity',
                customerMessage: 'The public listing shows no reviews.',
                actionKey: 'review_growth_strategy',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'reviews_latest_older_than_threshold',
                featureKey: 'reputation_intelligence',
                description: 'Latest observed review is older than the freshness threshold.',
                evaluator: 'newest_age_days',
                path: 'reviews',
                timestampField: 'timestamp',
                operator: '>',
                threshold: 180,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'The most recent visible review is older than 180 days.',
                actionKey: 'review_growth_strategy',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'reviews_unanswered',
                featureKey: 'reputation_intelligence',
                description: 'Sampled reviews have no owner answer.',
                evaluator: 'count_compare',
                path: 'reviews_unanswered',
                operator: '>',
                threshold: 0,
                severity: 'medium',
                classification: 'greplio_best_practice',
                customerMessage: 'Some sampled reviews have not received an owner reply.',
                actionKey: 'draft_review_reply',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'reviews_duplicate_ids',
                featureKey: 'reputation_intelligence',
                description: 'Duplicate review identifiers detected.',
                evaluator: 'duplicates',
                path: 'reviews',
                dedupeField: 'review_id',
                operator: 'has_duplicates',
                threshold: null,
                severity: 'medium',
                classification: 'data_quality_issue',
                customerMessage: 'The sampled review data contains duplicate records.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),

            // -----------------------------------------------------------------
            // Website health
            // -----------------------------------------------------------------
            $this->rule(
                id: 'website_not_available',
                featureKey: 'profile_optimization',
                description: 'Public website could not be reached.',
                evaluator: 'boolean',
                path: 'website.available',
                operator: 'is',
                threshold: false,
                severity: 'high',
                classification: 'confirmed_technical_defect',
                customerMessage: 'The website could not be reached during the check.',
                actionKey: 'confirm_website',
                requiresOwnerApproval: true,
            ),
            $this->rule(
                id: 'website_public_authorized_conflict',
                featureKey: 'profile_optimization',
                description: 'Website domain differs between public and authorized sources.',
                evaluator: 'field_change',
                currentPath: 'authorized.website_domain',
                previousPath: 'public.website_domain',
                operator: 'changed',
                threshold: null,
                severity: 'high',
                classification: 'contradictory',
                customerMessage: 'The website domain differs between your Google profile and the public listing.',
                actionKey: 'confirm_website',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Keyword demand
            // -----------------------------------------------------------------
            $this->rule(
                id: 'keyword_demand_unavailable',
                featureKey: 'keyword_intelligence',
                description: 'No national or local demand estimate is available.',
                evaluator: 'boolean',
                path: 'keywords.demand_unavailable',
                operator: 'is',
                threshold: true,
                severity: 'low',
                classification: 'data_quality_issue',
                customerMessage: 'Search demand could not be measured for this business.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),
            $this->rule(
                id: 'keyword_demand_declined',
                featureKey: 'keyword_intelligence',
                description: 'Keyword demand declined between observations.',
                evaluator: 'field_change',
                currentPath: 'snapshots.current.search_volume',
                previousPath: 'snapshots.previous.search_volume',
                operator: 'decreased',
                threshold: null,
                severity: 'low',
                classification: 'data_quality_issue',
                customerMessage: 'Measured search demand has decreased since the last observation.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),

            // -----------------------------------------------------------------
            // Geographic visibility
            // -----------------------------------------------------------------
            $this->rule(
                id: 'geo_top_three_under_threshold',
                featureKey: 'local_ranking_intelligence',
                description: 'Top-three sampled coverage is below the threshold.',
                evaluator: 'coverage_percent',
                path: 'rankings',
                within: 3,
                operator: '<',
                threshold: 50,
                severity: 'medium',
                classification: 'competitive_opportunity',
                customerMessage: 'The business appears in the top three in less than half of the sampled searches.',
                actionKey: 'local_ranking_strategy',
                requiresOwnerApproval: false,
            ),
            $this->rule(
                id: 'geo_valid_coverage_insufficient',
                featureKey: 'local_ranking_intelligence',
                description: 'Not enough valid ranking observations for a reliable measurement.',
                evaluator: 'count_compare',
                path: 'rankings_valid',
                operator: '<',
                threshold: 3,
                severity: 'low',
                classification: 'data_quality_issue',
                customerMessage: 'Not enough sampled searches completed to measure visibility reliably.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),

            // -----------------------------------------------------------------
            // Competitor comparison
            // -----------------------------------------------------------------
            $this->rule(
                id: 'competitor_review_count_below_median',
                featureKey: 'competitor_intelligence',
                description: 'Review count is below the sampled competitor median.',
                evaluator: 'numeric_compare',
                path: 'competitors.review_gap',
                operator: '<',
                threshold: 0,
                severity: 'medium',
                classification: 'competitive_opportunity',
                customerMessage: 'The business has fewer reviews than the middle of the sampled competitors.',
                actionKey: 'review_growth_strategy',
                requiresOwnerApproval: false,
            ),
            $this->rule(
                id: 'competitor_description_presence_low',
                featureKey: 'competitor_intelligence',
                description: 'Fewer sampled competitors have descriptions than expected.',
                evaluator: 'numeric_compare',
                path: 'competitors.description_share',
                operator: '<',
                threshold: 50,
                severity: 'low',
                classification: 'competitive_opportunity',
                customerMessage: 'Fewer than half of the sampled competitors show a description.',
                actionKey: 'confirm_business_description',
                requiresOwnerApproval: true,
            ),

            // -----------------------------------------------------------------
            // Profile change detection
            // -----------------------------------------------------------------
            $this->rule(
                id: 'profile_changed_between_snapshots',
                featureKey: 'profile_guard',
                description: 'A public profile field changed between snapshots.',
                evaluator: 'field_change',
                currentPath: 'snapshots.current.content_hash',
                previousPath: 'snapshots.previous.content_hash',
                operator: 'changed',
                threshold: null,
                severity: 'low',
                classification: 'data_quality_issue',
                customerMessage: 'The public profile changed since the previous observation.',
                actionKey: null,
                requiresOwnerApproval: false,
            ),
        ];
    }

    /**
     * @param  array<int, string>  $evidencePaths
     * @param  array<int, array{label: string, url: string}>  $sourceReferences
     */
    private function rule(
        string $id,
        string $featureKey,
        string $description,
        string $evaluator,
        string $operator,
        int|float|string|bool|null $threshold,
        string $severity,
        string $classification,
        string $customerMessage,
        bool $requiresOwnerApproval,
        ?string $path = null,
        ?string $actionKey = null,
        ?string $currentPath = null,
        ?string $previousPath = null,
        ?string $timestampField = null,
        ?string $dedupeField = null,
        int $within = 3,
        bool $missingIsInsufficient = true,
        array $evidencePaths = [],
        array $sourceReferences = [],
        ?string $previousVersion = null,
        bool $active = true,
    ): array {
        return [
            'id' => $id,
            'version' => $this->version(),
            'feature_key' => $featureKey,
            'description' => $description,
            'evidence_paths' => $evidencePaths === [] ? array_values(array_filter([$path, $currentPath, $previousPath])) : $evidencePaths,
            'evaluator' => $evaluator,
            'path' => $path,
            'current_path' => $currentPath,
            'previous_path' => $previousPath,
            'timestamp_field' => $timestampField,
            'dedupe_field' => $dedupeField,
            'within' => $within,
            'operator' => $operator,
            'threshold' => $threshold,
            'severity' => $severity,
            'classification' => $classification,
            'source_references' => $sourceReferences,
            'research_review_date' => self::RESEARCH_REVIEW_DATE,
            'customer_message' => $customerMessage,
            'action_key' => $actionKey,
            'requires_owner_approval' => $requiresOwnerApproval,
            'missing_is_insufficient' => $missingIsInsufficient,
            'previous_version' => $previousVersion,
            'active' => $active,
        ];
    }
}
