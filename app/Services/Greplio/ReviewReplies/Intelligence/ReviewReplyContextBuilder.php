<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 25B.3 (productionised in 25C) — builds the verified context packet the
 * review-reply intelligence generator and the quality director both receive for
 * one review. This is the production builder; the forensic benchmark and smoke
 * command call it through the same code path.
 *
 * Context truth before context usage: the canonical verified Google profile is
 * the reference for business name, address and categories. When the stored
 * location record contradicts the verified profile (for example a wrong city),
 * the conflicting fields are withheld from the packet and a context warning is
 * recorded instead of guessing.
 *
 * The current Greplio suggested reply is deliberately NOT included, so the
 * vNext candidate is produced independently.
 */
class ReviewReplyContextBuilder
{
    public function __construct(
        private readonly ReviewReplyContextTrustService $trust = new ReviewReplyContextTrustService,
        private readonly ReviewReplyDirectContactResolver $directContact = new ReviewReplyDirectContactResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $review
     * @param  array<int, array<string, mixed>>  $settings  tenant/location AI reply settings
     * @param  array<int, string>  $recentReplies
     * @param  array<string, mixed>|null  $profileContext
     * @param  array<int, string>  $extraReminders  additional instruction reminders (for example a repair instruction)
     * @return array<string, mixed>
     */
    public function build(array $review, array $settings, array $recentReplies, ?array $profileContext = null, array $extraReminders = []): array
    {
        $active = $this->activeSettings($review, $settings);
        $trust = $this->trust->evaluate(
            [
                'name' => data_get($review, 'location.name'),
                'city' => data_get($review, 'location.city'),
                'state' => data_get($review, 'location.state'),
                'country' => data_get($review, 'location.country'),
            ],
            $profileContext,
        );
        $localContextWithheld = ($trust['level'] ?? null) === ReviewReplyContextTrustService::LEVEL_CONFLICTING;
        $directContact = $this->directContact->resolve(
            $profileContext,
            [
                'phone' => data_get($review, 'location.phone'),
                'website_url' => data_get($review, 'location.website_url'),
            ],
            $active,
        );

        return [
            'review' => [
                'review_id' => $review['review_id'] ?? null,
                'location_id' => data_get($review, 'location.id'),
                'rating' => data_get($review, 'rating'),
                'rating_scale' => data_get($review, 'rating_max', 5),
                'reviewer_display_name' => $review['reviewer_name'] ?? null,
                'review_text' => $review['review_text'] ?: null,
                'review_language' => $review['original_language'] ?? null,
                'reviewed_at' => $review['reviewed_at'] ?? null,
                'is_rating_only' => blank($review['review_text'] ?? null),
                'review_type_hint' => $this->reviewTypeHint($review),
                'risk_level' => data_get($review, 'risk.risk_level'),
                'risk_category' => data_get($review, 'risk.category'),
                'complaint_categories' => data_get($review, 'risk.complaint_categories'),
                'reportability_status' => data_get($review, 'reportability.status'),
                'sentiment' => data_get($review, 'analysis.sentiment') ?? data_get($review, 'draft.sentiment'),
                'already_has_public_owner_reply' => filled($review['owner_reply_text'] ?? null) || filled($review['owner_answer'] ?? null),
            ],
            'business' => [
                'name' => $trust['business_name'] ?? data_get($review, 'location.name'),
                'city' => $localContextWithheld ? null : ($trust['city'] ?? data_get($review, 'location.city')),
                'state' => $localContextWithheld ? null : ($trust['state'] ?? data_get($review, 'location.state')),
                'country' => $localContextWithheld ? null : ($trust['country'] ?? data_get($review, 'location.country')),
                'primary_category' => $trust['primary_category'] ?? null,
                'additional_categories' => $trust['additional_categories'] ?? [],
                'verified_profile_address' => $trust['verified_profile_address'] ?? null,
                'local_context_withheld' => $localContextWithheld,
                'verified_services' => [],
                'public_business_phone' => data_get($review, 'location.phone'),
                'website' => data_get($review, 'location.website_url'),
                'direct_contact' => $directContact,
            ],
            'context_trust' => [
                'level' => $trust['level'] ?? ReviewReplyContextTrustService::LEVEL_UNVERIFIED,
                'warnings' => $trust['warnings'] ?? [],
                'local_context_withheld' => $localContextWithheld,
            ],
            'brand_voice' => [
                'tone' => data_get($active, 'tone'),
                'seo_mode' => data_get($active, 'seo_mode', 'balanced'),
                'approved_phrases' => data_get($active, 'approved_phrases', []),
                'forbidden_phrases' => data_get($active, 'forbidden_phrases', []),
            ],
            'sensitivity' => [
                'risk_level' => data_get($review, 'risk.risk_level'),
                'risk_category' => data_get($review, 'risk.category'),
                'risk_score' => data_get($review, 'risk.risk_score'),
                'complaint_categories' => data_get($review, 'risk.complaint_categories'),
                'reportability_status' => data_get($review, 'reportability.status'),
                'recommended_policy_category' => data_get($review, 'reportability.recommended_policy_category'),
                'sentiment' => data_get($review, 'analysis.sentiment') ?? data_get($review, 'draft.sentiment'),
                'requires_human_escalation' => (bool) data_get($review, 'draft.requires_human_escalation', false),
                'sensitive_case_context' => in_array(Str::lower((string) data_get($review, 'risk.risk_level')), ['high', 'critical'], true)
                    || Str::lower((string) data_get($review, 'reportability.status')) !== '',
            ],
            'recent_replies_to_avoid_repeating' => array_slice($recentReplies, 0, 6),
            'instruction_reminders' => array_values(array_filter(array_merge(
                $localContextWithheld
                    ? ['The stored location city/region conflicts with the verified Google profile, so no city, region or country is provided. Do not mention any city, region or country in the reply, and do not guess one.']
                    : [],
                [
                    'Write the reply in the language of the review text.',
                    'Use only the review, the rating and the verified business context above.',
                    'When the review contains useful details, a generic reply is a quality failure: use the most meaningful one to three details naturally, without listing every detail.',
                    'Choose the CTA from the full review and context; never map it mechanically from the star rating.',
                    'Do not reuse the openings, closings, apologies or CTA wording of the recent replies shown; vary naturally instead of rotating synonyms.',
                    'Never invent a phone number, email, manager name, URL or opening hours.',
                    'DIRECT_CONTACT may only be used when business.direct_contact.available is true; invite contact through that channel without pasting contact details and never invent one. When no channel is available, do not force DIRECT_CONTACT: choose SECOND_CHANCE, CONTINUE_RELATIONSHIP, TRY_AGAIN_AFTER_RESOLUTION, THANK_ONLY or NO_CTA instead, or say only that you would like to understand what happened.',
                    'Acknowledge what the customer said; do not turn it into knowledge the business is asserting. Never state staff habits or reactions, staff availability, booking outcomes, quieter or busier times, transport or parking advice, or future fixes unless the verified context proves them. "Thanks for recognising Melly and the service she gave you" is grounded; "that is what Melly does best, you know where to find her" is not.',
                    'Never ask for review removal, rating changes or a new review, and never offer anything in exchange for review changes.',
                    'Natural local relevance from the verified context is welcome; human quality beats keyword insertion and keyword stuffing is never acceptable.',
                    'The business name, city, category and local context are OPTIONAL tools: use them only when they genuinely improve this specific reply, never merely for SEO or variation.',
                    'For a rating-only review, write ONE or TWO natural sentences. A business name, city and a CTA are all optional; never force them just to add local relevance.',
                    'Never promise an internal action (for example "I will discuss this with the team", "we will make sure they see this", "this will be fixed"). Only claim an action when the verified context proves it will happen; otherwise say what you can truthfully say (we take this seriously, we would like to understand what happened, please contact the management team).',
                    'The verified business name, primary category and additional categories may be used naturally; never invent a ranking claim such as "best X in Y".',
                    'If the review raises discrimination, safety, legal, billing or privacy concerns, write the strongest safe, useful reply: do not argue and make no unsupported admission.',
                    'If the review is about someone else\'s experience, acknowledge the concern, never ask the third party to collect or publicly post another person\'s private details, and invite the directly affected guest to contact the business.',
                ],
                $extraReminders,
            ))),
        ];
    }

    /**
     * Production entry point: build the approved context packet from the stored
     * review, its analysis evidence and the verified Google profile.
     *
     * @param  array<int, string>  $recentReplies
     * @param  array<string, mixed>|null  $profileContext
     * @param  array<int, string>  $extraReminders
     * @return array<string, mixed>
     */
    public function buildForReview(
        Review $review,
        ?ReviewAnalysisResult $analysis = null,
        array $recentReplies = [],
        ?array $profileContext = null,
        array $extraReminders = [],
    ): array {
        $review->loadMissing(['location', 'latestOpenRiskAlert', 'latestReportabilityAnalysis']);
        $riskLevel = data_get($review, 'latestOpenRiskAlert.risk_level');
        $reportabilityStatus = data_get($review, 'latestReportabilityAnalysis.status');

        return $this->build(
            [
                'review_id' => $review->id,
                'location' => [
                    'id' => $review->location_id,
                    'name' => data_get($review, 'location.name'),
                    'city' => data_get($review, 'location.city'),
                    'state' => data_get($review, 'location.state'),
                    'country' => data_get($review, 'location.country'),
                    'phone' => data_get($review, 'location.phone'),
                    'website_url' => data_get($review, 'location.website_url'),
                ],
                'rating' => $review->rating,
                'rating_max' => $review->rating_max,
                'reviewer_name' => $review->reviewer_name,
                'review_text' => $review->review_text,
                'original_language' => $review->original_language,
                'reviewed_at' => data_get($review, 'reviewed_at'),
                'owner_reply_text' => $review->owner_reply_text,
                'owner_answer' => $review->owner_answer,
                /*
                 * Risk context: the open risk alert is preferred, and when a
                 * review carries a medium/high risk assessment without an open
                 * alert row the analysis evidence is used instead. Both are
                 * stored Greplio assessments; nothing is inferred.
                 */
                'risk' => filled($riskLevel) ? [
                    'risk_level' => $riskLevel,
                    'risk_score' => data_get($review, 'latestOpenRiskAlert.risk_score'),
                    'category' => data_get($review, 'latestOpenRiskAlert.category'),
                    'complaint_categories' => data_get($review, 'latestOpenRiskAlert.complaint_categories'),
                ] : ($analysis === null || blank($analysis->risk_level) ? null : [
                    'risk_level' => $analysis->risk_level,
                    'risk_score' => $analysis->risk_score,
                    'category' => null,
                    'complaint_categories' => $analysis->complaint_categories,
                ]),
                'reportability' => blank($reportabilityStatus) ? null : [
                    'status' => $reportabilityStatus,
                    'recommended_policy_category' => data_get($review, 'latestReportabilityAnalysis.recommended_policy_category'),
                ],
                'analysis' => $analysis === null ? null : [
                    'sentiment' => $analysis->sentiment,
                ],
                'draft' => [
                    'sentiment' => $analysis?->sentiment ?? $review->sentiment,
                    'requires_human_escalation' => false,
                ],
            ],
            $this->settingsForReview($review),
            $recentReplies,
            $profileContext ?? $this->profileContextForLocation($review->location_id),
            $extraReminders,
        );
    }

    /**
     * Tenant + location AI reply settings in the array shape the context builder
     * and the direct-contact resolver expect.
     *
     * @return array<int, array<string, mixed>>
     */
    public function settingsForReview(Review $review): array
    {
        $settings = [];

        try {
            $rows = DB::table('ai_reply_settings')
                ->where('tenant_id', $review->tenant_id)
                ->get();
        } catch (Throwable) {
            return [];
        }

        foreach ($rows as $row) {
            $settings[] = [
                'id' => (int) $row->id,
                'location_id' => $row->location_id === null ? null : (int) $row->location_id,
                'enabled' => (bool) $row->enabled,
                'seo_mode' => $row->seo_mode,
                'tone' => $row->tone,
                'offline_resolution_enabled' => (bool) $row->offline_resolution_enabled,
                'reply_contact_label' => $row->reply_contact_label,
                'reply_contact_email' => $row->reply_contact_email,
                'reply_contact_phone' => $row->reply_contact_phone,
                'approved_phrases' => json_decode((string) $row->approved_phrases, true) ?: [],
                'forbidden_phrases' => json_decode((string) $row->forbidden_phrases, true) ?: [],
            ];
        }

        return $settings;
    }

    /**
     * The verified Google/provider profile snapshot for a location, used as the
     * reference for business name, address and categories.
     *
     * @return array<string, mixed>|null
     */
    public function profileContextForLocation(?int $locationId): ?array
    {
        if ($locationId === null) {
            return null;
        }

        $row = DB::table('business_profile_snapshots')
            ->where('location_id', $locationId)
            ->orderBy('id')
            ->first(['business_name', 'address', 'phone', 'website', 'primary_category', 'additional_categories']);

        if ($row === null) {
            return null;
        }

        $additional = json_decode((string) $row->additional_categories, true);

        return [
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

    /**
     * @param  array<string, mixed>  $review
     */
    public function reviewTypeHint(array $review): string
    {
        $text = (string) ($review['review_text'] ?? '');
        $rating = (int) ($review['rating'] ?? 0);
        $riskLevel = Str::lower((string) data_get($review, 'risk.risk_level', ''));
        $reportability = Str::lower((string) data_get($review, 'reportability.status', ''));

        if (in_array($riskLevel, ['high', 'critical'], true) || Str::contains($reportability, ['reportable', 'policy', 'escalat'])) {
            return 'sensitive_or_third_party';
        }

        if (trim($text) === '') {
            return 'rating_only';
        }

        if ($rating >= 4) {
            return Str::wordCount($text) <= 20 ? 'short_positive' : 'detailed_positive';
        }

        if ($rating === 3) {
            return 'mixed';
        }

        return 'negative';
    }

    /**
     * @param  array<string, mixed>  $review
     * @param  array<int, array<string, mixed>>  $settings
     * @return array<string, mixed>
     */
    private function activeSettings(array $review, array $settings): array
    {
        $locationId = data_get($review, 'location.id');

        foreach ($settings as $setting) {
            if (($setting['location_id'] ?? null) === $locationId) {
                return $setting;
            }
        }

        foreach ($settings as $setting) {
            if (($setting['location_id'] ?? null) === null) {
                return $setting;
            }
        }

        return [];
    }
}
