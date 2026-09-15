<?php

namespace App\Services\Greplio\Forensics;

use Illuminate\Support\Str;

/**
 * Step 25A.2 — builds the verified context packet the vNext DeepSeek generator
 * and the quality director both receive for one review.
 *
 * Only verified business data is included: the public business profile fields
 * and the configured AI reply settings. The current Greplio suggested reply is
 * deliberately NOT included, so the vNext candidate is produced independently.
 */
final class ReviewReplyVNextContextBuilder
{
    /**
     * @param  array<string, mixed>  $review
     * @param  array<int, array<string, mixed>>  $settings  tenant/location AI reply settings
     * @param  array<int, string>  $recentReplies
     * @return array<string, mixed>
     */
    public function build(array $review, array $settings, array $recentReplies): array
    {
        $active = $this->activeSettings($review, $settings);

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
                'name' => data_get($review, 'location.name'),
                'city' => data_get($review, 'location.city'),
                'state' => data_get($review, 'location.state'),
                'country' => data_get($review, 'location.country'),
                'public_business_phone' => data_get($review, 'location.phone'),
                'website' => data_get($review, 'location.website_url'),
                'reply_contact_label' => data_get($active, 'reply_contact_label', 'management team'),
                'verified_reply_contact_channel_available' => data_get($active, 'has_reply_contact_email', false)
                    || data_get($active, 'has_reply_contact_phone', false),
                'verified_contact_details_provided' => false,
            ],
            'brand_voice' => [
                'tone' => data_get($active, 'tone'),
                'seo_mode' => data_get($active, 'seo_mode', 'balanced'),
                'approved_phrases' => data_get($active, 'approved_phrases', []),
                'forbidden_phrases' => data_get($active, 'forbidden_phrases', []),
            ],
            'recent_replies_to_avoid_repeating' => array_slice($recentReplies, 0, 6),
            'instruction_reminders' => [
                'Write the reply in the language of the review text.',
                'Use only the review, the rating and the verified business context above.',
                'Never invent a phone number, email, manager name, URL or opening hours.',
                'No private contact details are provided here: if a direct contact invitation fits, keep it generic and truthful (for example, ask the customer to contact the team directly).',
                'Never ask for review removal, rating changes or a new review, and never offer anything in exchange for review changes.',
                'Natural local relevance is welcome; keyword stuffing is not.',
            ],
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
