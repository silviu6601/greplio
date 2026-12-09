<?php

namespace App\Services\ProfileAudit;

/**
 * Versioned catalogue of deterministic audit rules.
 *
 * Rules are typed, data-only definitions; no rule contains executable code.
 * The PHP definitions are safe seed defaults. Admin-approved overrides are
 * merged at runtime from {@see DeterministicRuleOverrides} so thresholds,
 * severity, wording and evidence requirements can change without editing PHP.
 */
class DeterministicAuditRuleRegistry
{
    private const RESEARCH_REVIEW_DATE = '2026-12-09';

    private const GBP_DOCS = 'https://support.google.com/business/answer/7091';

    private const GBP_HOURS = 'https://support.google.com/business/answer/6303076';

    private const GBP_SERVICE_AREA = 'https://support.google.com/business/answer/3038163';

    private const GBP_POSTS = 'https://support.google.com/business/answer/7342169';

    private const GBP_REVIEWS = 'https://support.google.com/business/answer/3474122';

    private const GBP_ATTRIBUTES = 'https://support.google.com/business/answer/16816815';

    private const DFS_DOCS = 'https://docs.dataforseo.com/v3/business_data/google/overview/';

    private const GBP_API = 'https://developers.google.com/my-business/reference/businessinformation/rest/v1/locations';

    public function __construct(
        private readonly DeterministicRuleOverrides $overrides,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        $overrides = $this->overrides->active();

        return collect($this->rules())
            ->map(fn (array $rule): array => array_merge(
                $rule,
                (array) ($overrides[$rule['id']] ?? []),
            ))
            ->keyBy('id')
            ->all();
    }

    /**
     * @return array<string, mixed>|null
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
            // Business identity
            $this->rule('public_business_name_missing', 'business_understanding', 'Public listing has no business name.', 'empty', 'profile.business_name', 'is', 'empty', 'critical', 'confirmed_technical_defect', 'The public listing does not show a business name.', 'confirm_business_name', true, [self::GBP_DOCS]),
            $this->rule('public_primary_category_missing', 'profile_optimization', 'Public listing has no primary category.', 'empty', 'profile.category', 'is', 'empty', 'critical', 'official_google_requirement', 'The public listing does not show a primary category.', 'confirm_primary_category', true, [self::GBP_API]),
            $this->rule('public_primary_category_conflict', 'profile_optimization', 'Authorized primary category conflicts with the public category.', 'field_change', null, 'changed', null, 'high', 'data_quality_issue', 'The category on your Google profile differs from the publicly visible category.', 'confirm_primary_category', true, [self::GBP_API, self::DFS_DOCS], currentPath: 'authorized.category', previousPath: 'profile.category'),
            $this->rule('public_address_missing', 'business_understanding', 'Public listing has no address.', 'empty', 'profile.address', 'is', 'empty', 'high', 'confirmed_technical_defect', 'The public listing does not show an address.', 'confirm_address', true, [self::GBP_SERVICE_AREA], applicableConditions: ['service_area_business' => false]),
            $this->rule('public_phone_missing', 'profile_optimization', 'Public listing has no phone number.', 'empty', 'profile.phone', 'is', 'empty', 'high', 'greplio_best_practice', 'The public listing does not show a phone number.', 'confirm_primary_phone', true, [self::GBP_DOCS]),

            // Profile completeness
            $this->rule('public_description_missing', 'profile_optimization', 'Public listing has no business description.', 'empty', 'profile.description', 'is', 'empty', 'medium', 'greplio_best_practice', 'The public listing does not show a business description.', 'confirm_business_description', true, [self::GBP_DOCS]),
            $this->rule('public_description_too_long', 'profile_optimization', 'Public description exceeds Google guidance.', 'numeric_compare', 'profile.description_length', '>', 750, 'medium', 'official_google_recommendation', 'The description is longer than Google recommends.', 'confirm_business_description', true, [self::GBP_DOCS]),
            $this->rule('public_website_missing', 'profile_optimization', 'Public listing has no website.', 'empty', 'profile.website', 'is', 'empty', 'high', 'greplio_best_practice', 'The public listing does not show a website.', 'confirm_website', true, [self::GBP_DOCS]),
            $this->rule('public_website_authorized_conflict', 'profile_optimization', 'Public website conflicts with the authorized website.', 'field_change', null, 'changed', null, 'high', 'data_quality_issue', 'The website shown publicly differs from the website on your Google profile.', 'confirm_website', true, [self::GBP_API, self::DFS_DOCS], currentPath: 'authorized.website', previousPath: 'profile.website'),

            // Categories
            $this->rule('public_duplicate_category_ids', 'category_intelligence', 'Duplicate category identifiers detected.', 'duplicates', 'profile.category_ids', 'has_duplicates', null, 'medium', 'data_quality_issue', 'The category data contains a duplicate entry.', null, false, [self::GBP_API], dedupeField: 'id'),
            $this->rule('public_additional_categories_missing', 'category_intelligence', 'No additional categories are visible publicly.', 'count_compare', 'profile.additional_categories', '==', 0, 'low', 'competitive_opportunity', 'No additional categories are visible; we can check whether any apply.', 'confirm_secondary_categories', true, [self::GBP_API]),

            // Services and products
            $this->rule('authorized_services_explicit_empty', 'service_intelligence', 'Authorized service list is explicitly empty.', 'empty', 'authorized.service_items', 'is', 'empty', 'medium', 'competitive_opportunity', 'No structured services are set on the Google profile.', 'confirm_services', true, [self::GBP_API], applicableConditions: ['has_services' => true]),
            $this->rule('authorized_service_descriptions_missing', 'service_intelligence', 'Services are set but none have descriptions.', 'count_compare', 'authorized.service_descriptions', '==', 0, 'low', 'competitive_opportunity', 'Services are set but do not have descriptions.', 'confirm_service_descriptions', true, [self::GBP_API], applicableConditions: ['has_services' => true]),
            $this->rule('services_duplicate_titles', 'service_intelligence', 'Duplicate service titles detected.', 'duplicates', 'profile.services', 'has_duplicates', null, 'low', 'data_quality_issue', 'The service list contains duplicate entries.', null, false, [self::GBP_API], dedupeField: 'title'),
            $this->rule('services_missing_descriptions', 'service_intelligence', 'Some visible services have no description.', 'count_compare', 'profile.services_missing_description', '>', 0, 'low', 'competitive_opportunity', 'Some visible services do not have a description.', 'confirm_service_descriptions', true, [self::GBP_API], applicableConditions: ['has_services' => true]),
            $this->rule('service_price_currency_inconsistent', 'service_intelligence', 'Services use more than one currency.', 'boolean', 'profile.services.currency_inconsistent', 'is', true, 'medium', 'data_quality_issue', 'Service prices use more than one currency; this should be confirmed.', 'confirm_services', true, [self::GBP_API]),

            // Attributes and accessibility
            $this->rule('public_wheelchair_attribute_unset', 'profile_optimization', 'Wheelchair-accessible entrance attribute is unset.', 'empty', 'profile.wheelchair_accessible', 'is', 'empty', 'medium', 'competitive_opportunity', 'We cannot tell from public data whether the entrance is wheelchair accessible.', 'confirm_attribute', true, [self::GBP_ATTRIBUTES], applicableConditions: ['has_customer_facing_premises' => true]),
            $this->rule('public_applicable_attributes_unset', 'profile_optimization', 'Applicable attributes are not set publicly.', 'count_compare', 'profile.available_attributes', '==', 0, 'low', 'competitive_opportunity', 'Relevant attributes are not set publicly.', 'confirm_attribute', true, [self::GBP_ATTRIBUTES], applicableConditions: ['has_customer_facing_premises' => true]),

            // Opening hours
            $this->rule('public_hours_missing', 'profile_optimization', 'Public listing has no opening hours.', 'empty', 'profile.work_hours', 'is', 'empty', 'medium', 'greplio_best_practice', 'The public listing does not show opening hours.', 'confirm_opening_hours', true, [self::GBP_HOURS]),
            $this->rule('authorized_hours_public_conflict', 'profile_optimization', 'Authorized hours conflict with public hours.', 'field_change', null, 'changed', null, 'medium', 'data_quality_issue', 'Opening hours on your Google profile differ from the publicly visible hours.', 'confirm_opening_hours', true, [self::GBP_HOURS], currentPath: 'authorized.regular_hours', previousPath: 'profile.work_hours'),
            $this->rule('public_hours_all_day_every_day', 'profile_optimization', 'Hours are shown as open 24 hours every day.', 'boolean', 'profile.hours_all_day_every_day', 'is', true, 'high', 'data_quality_issue', 'Every day is shown as open for 24 hours; please confirm this is intentional.', 'confirm_opening_hours', true, [self::GBP_HOURS]),

            // Photos and media
            $this->rule('public_photo_count_zero', 'photography_intelligence', 'Public photo count is explicitly zero.', 'numeric_compare', 'profile.total_photos', '==', 0, 'medium', 'greplio_best_practice', 'No photos are visible on the public listing.', 'upload_business_photo', true, [self::GBP_DOCS], requiredStates: ['explicit_zero'], maxEvidenceAgeDays: 30),
            $this->rule('public_photo_count_limited', 'photography_intelligence', 'Public photo count is limited.', 'numeric_compare', 'profile.total_photos', '<=', 10, 'low', 'competitive_opportunity', 'Few photos are visible on the public listing.', 'upload_business_photo', true, [self::GBP_DOCS], requiredStates: ['observed', 'explicit_zero'], maxEvidenceAgeDays: 30),
            $this->rule('public_logo_not_observed', 'photography_intelligence', 'No logo is observed on the public listing.', 'empty', 'profile.logo', 'is', 'empty', 'low', 'greplio_best_practice', 'No logo is visible on the public listing.', 'upload_logo', true, [self::GBP_DOCS]),

            // Google posts
            $this->rule('posts_none_returned', 'content_intelligence', 'No public posts were returned.', 'count_compare', 'posts', '==', 0, 'low', 'competitive_opportunity', 'No recent posts are visible on the public listing.', 'draft_google_post', true, [self::GBP_POSTS, self::DFS_DOCS], minCompleteness: 'complete'),
            $this->rule('posts_latest_older_than_threshold', 'content_intelligence', 'Latest observed post is older than the freshness threshold.', 'newest_age_days', 'posts', '>', 30, 'low', 'competitive_opportunity', 'The most recent visible post is older than 30 days.', 'draft_google_post', true, [self::GBP_POSTS], timestampField: 'observed_at', maxEvidenceAgeDays: 365),
            $this->rule('posts_duplicate_text', 'content_intelligence', 'Repeated post text detected in the sampled posts.', 'duplicates', 'posts', 'has_duplicates', null, 'low', 'data_quality_issue', 'Some visible posts repeat the same text.', null, false, [self::GBP_POSTS], dedupeField: 'post_text'),

            // Reviews and reputation
            $this->rule('reviews_count_zero', 'reputation_intelligence', 'Review count is explicitly zero.', 'numeric_compare', 'profile.rating.votes_count', '==', 0, 'medium', 'competitive_opportunity', 'The public listing shows no reviews.', 'review_growth_strategy', true, [self::GBP_REVIEWS], requiredStates: ['explicit_zero']),
            $this->rule('reviews_latest_older_than_threshold', 'reputation_intelligence', 'Latest observed review is older than the freshness threshold.', 'newest_age_days', 'reviews', '>', 30, 'low', 'competitive_opportunity', 'The most recent visible review is older than 30 days.', 'review_growth_strategy', true, [self::GBP_REVIEWS], timestampField: 'observed_at', maxEvidenceAgeDays: 365),
            $this->rule('reviews_unanswered', 'reputation_intelligence', 'Sampled reviews have no owner answer.', 'count_compare', 'reviews_unanswered', '>', 0, 'medium', 'greplio_best_practice', 'Some sampled reviews have not received an owner reply.', 'draft_review_reply', true, [self::GBP_REVIEWS], minCompleteness: 'partial'),
            $this->rule('reviews_duplicate_ids', 'reputation_intelligence', 'Duplicate review identifiers detected.', 'duplicates', 'reviews', 'has_duplicates', null, 'medium', 'data_quality_issue', 'The sampled review data contains duplicate records.', null, false, [self::GBP_REVIEWS], dedupeField: 'review_id'),
            $this->rule('rating_distribution_reconciles', 'reputation_intelligence', 'Rating distribution does not reconcile with the review count.', 'boolean', 'profile.rating.distribution_reconciles', 'is', false, 'medium', 'data_quality_issue', 'The star distribution does not add up to the displayed review count.', null, false, [self::GBP_REVIEWS]),

            // Website health
            $this->rule('website_not_available', 'profile_optimization', 'Public website could not be reached.', 'boolean', 'website.available', 'is', false, 'high', 'confirmed_technical_defect', 'The website could not be reached during the check.', 'confirm_website', true, [self::GBP_DOCS]),
            $this->rule('website_public_authorized_conflict', 'profile_optimization', 'Website domain differs between public and authorized sources.', 'field_change', null, 'changed', null, 'high', 'data_quality_issue', 'The website domain differs between your Google profile and the public listing.', 'confirm_website', true, [self::GBP_API, self::DFS_DOCS], currentPath: 'authorized.website_domain', previousPath: 'profile.website_domain'),

            // Keyword demand
            $this->rule('keyword_demand_unavailable', 'keyword_intelligence', 'No national or local demand estimate is available.', 'boolean', 'keywords.demand_unavailable', 'is', true, 'low', 'data_quality_issue', 'Search demand could not be measured for this business.', null, false, [self::DFS_DOCS]),
            $this->rule('keyword_demand_declined', 'keyword_intelligence', 'Keyword demand declined between observations.', 'field_change', null, 'decreased', null, 'low', 'data_quality_issue', 'Measured search demand has decreased since the last observation.', null, false, [self::DFS_DOCS], currentPath: 'snapshots.current.search_volume', previousPath: 'snapshots.previous.search_volume'),

            // Geographic visibility
            $this->rule('geo_top_three_under_threshold', 'local_ranking_intelligence', 'Top-three sampled coverage is below the threshold.', 'coverage_percent', 'rankings', '<', 50, 'medium', 'competitive_opportunity', 'The business appears in the top three in less than half of the sampled searches.', 'local_ranking_strategy', false, [self::DFS_DOCS], within: 3),
            $this->rule('geo_valid_coverage_insufficient', 'local_ranking_intelligence', 'Not enough valid ranking observations for a reliable measurement.', 'count_compare', 'rankings_valid', '<', 3, 'low', 'data_quality_issue', 'Not enough sampled searches completed to measure visibility reliably.', null, false, [self::DFS_DOCS]),

            // Competitor comparison
            $this->rule('competitor_review_count_below_median', 'competitor_intelligence', 'Review count is below the sampled competitor median.', 'numeric_compare', 'competitors.review_gap', '<', 0, 'medium', 'competitive_opportunity', 'The business has fewer reviews than the middle of the sampled competitors.', 'review_growth_strategy', false, [self::GBP_REVIEWS]),
            $this->rule('competitor_description_presence_low', 'competitor_intelligence', 'Fewer sampled competitors have descriptions than expected.', 'numeric_compare', 'competitors.description_share', '<', 50, 'low', 'competitive_opportunity', 'Fewer than half of the sampled competitors show a description.', 'confirm_business_description', true, [self::GBP_DOCS]),

            // Profile change detection
            $this->rule('profile_changed_between_snapshots', 'profile_guard', 'A public profile field changed between snapshots.', 'field_change', null, 'changed', null, 'low', 'data_quality_issue', 'The public profile changed since the previous observation.', null, false, [self::GBP_API], currentPath: 'snapshots.current.content_hash', previousPath: 'snapshots.previous.content_hash'),
        ];
    }

    /**
     * @param  array<int, string>  $sourceReferences
     * @param  array<string, mixed>  $applicableConditions
     * @param  array<int, string>  $requiredStates
     */
    private function rule(
        string $id,
        string $featureKey,
        string $description,
        string $evaluator,
        ?string $path,
        string $operator,
        int|float|string|bool|null $threshold,
        string $severity,
        string $classification,
        string $customerMessage,
        ?string $actionKey,
        bool $requiresOwnerApproval,
        array $sourceReferences,
        ?string $currentPath = null,
        ?string $previousPath = null,
        ?string $timestampField = null,
        ?string $dedupeField = null,
        int $within = 3,
        array $applicableConditions = [],
        array $requiredStates = [],
        string $minCompleteness = 'unknown',
        ?int $maxEvidenceAgeDays = null,
    ): array {
        return [
            'id' => $id,
            'version' => $this->version(),
            'feature_key' => $featureKey,
            'description' => $description,
            'evidence_paths' => array_values(array_filter([$path, $currentPath, $previousPath])),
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
            'applicable_conditions' => $applicableConditions,
            'required_states' => $requiredStates,
            'min_completeness' => $minCompleteness,
            'max_evidence_age_days' => $maxEvidenceAgeDays,
            'previous_version' => null,
            'active' => true,
        ];
    }
}
