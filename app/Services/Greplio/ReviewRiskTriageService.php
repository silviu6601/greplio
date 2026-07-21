<?php

namespace App\Services\Greplio;

use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReviewRiskAlert;
use Illuminate\Support\Str;

class ReviewRiskTriageService
{
    public const TRIAGE_VERSION = 'v1';

    public const SOURCE_DETERMINISTIC = 'deterministic';

    public const SOURCE_AI = 'ai';

    public const SOURCE_FALLBACK = 'fallback';

    /**
     * Compute and optionally store triage for a single alert.
     *
     * @return array<string, mixed>
     */
    public function computeTriage(ReviewRiskAlert $alert, bool $force = false, bool $useAi = false): array
    {
        $existing = $alert->metadata['risk_alert_triage'] ?? null;

        if ($existing !== null && ! $force) {
            return ['skipped' => true, 'reason' => 'existing', 'alert_id' => $alert->id];
        }

        $brandVoice = BrandVoiceSetting::query()->where('tenant_id', $alert->tenant_id)->first();
        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $alert->tenant_id)->first();
        $aiSetting = AiReplySetting::query()
            ->where('tenant_id', $alert->tenant_id)
            ->where(function ($q) use ($alert) {
                $q->whereNull('location_id')->orWhere('location_id', $alert->location_id);
            })
            ->orderByRaw('location_id IS NULL ASC')
            ->first();

        $triage = $this->buildDeterministicTriage($alert, $brandVoice, $industry, $aiSetting);
        $triage['source'] = self::SOURCE_DETERMINISTIC;
        $triage['model'] = null;

        if ($useAi) {
            $triage['quality_flags'][] = 'ai_requested_but_not_called';
        }

        $metadata = $alert->metadata ?? [];
        $metadata['risk_alert_triage'] = $triage;
        $alert->update(['metadata' => $metadata]);

        return ['created' => true, 'alert_id' => $alert->id, 'source' => $triage['source']];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeterministicTriage(
        ReviewRiskAlert $alert,
        ?BrandVoiceSetting $brandVoice,
        ?IndustryOnboardingSetting $industry,
        ?AiReplySetting $aiSetting
    ): array {
        $review = $alert->review;
        $text = $review === null ? '' : (string) $review->review_text;
        $isRatingOnly = blank($text) || mb_strlen(trim($text)) < 10;

        $biggestRisk = $alert->getBiggestRiskAttribute();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();
        $evidence = $alert->getEvidenceAttribute();
        $signals = $alert->getRiskSignalsAttribute();

        $isCritical = $severity === 'critical';
        $isHigh = $severity === 'high';
        $rating = $review?->rating ?? 0;

        // Public reply allowed — respects AI reply settings per severity
        $aiEnabled = $aiSetting?->enabled ?? false;
        $publicReplyAllowed = $aiEnabled;
        $humanReviewRequired = false;
        $qualityFlags = [];

        if (! $aiEnabled) {
            $qualityFlags[] = 'ai_drafts_disabled';
        }

        // Per-severity AI permission
        if ($isCritical && $aiSetting !== null && ! $aiSetting->allow_ai_for_critical_risk) {
            $publicReplyAllowed = false;
            $qualityFlags[] = 'critical_public_reply_blocked';
        }

        if ($isHigh && $aiSetting !== null && ! $aiSetting->allow_ai_for_high_risk) {
            $publicReplyAllowed = false;
            $qualityFlags[] = 'high_public_reply_blocked';
        }

        // Approval mode
        if ($aiSetting !== null && $aiSetting->approval_mode === AiReplySetting::APPROVAL_ALWAYS_REVIEW) {
            $humanReviewRequired = true;
        }

        if ($aiSetting !== null && $rating <= $aiSetting->require_approval_for_rating_lte) {
            $humanReviewRequired = true;
        }

        if ($humanReviewRequired) {
            $qualityFlags[] = 'human_review_required';
        }

        // Rating-only / empty should always be low urgency
        if ($isRatingOnly && ! in_array($biggestRisk, ['Low rating', 'Low urgency'], true)) {
            $qualityFlags[] = 'classification_mismatch_rating_only';
        }

        // Forbidden phrases check
        $forbiddenHits = [];
        if ($brandVoice !== null && $brandVoice->forbidden_phrases !== null) {
            $lowerText = Str::lower($text);

            foreach ($brandVoice->forbidden_phrases as $phrase) {
                if (filled($phrase) && Str::contains($lowerText, Str::lower((string) $phrase))) {
                    $forbiddenHits[] = $phrase;
                }
            }
        }

        if ($forbiddenHits !== []) {
            $qualityFlags[] = 'forbidden_phrase_in_review';
        }

        // Brand voice snapshot with business type
        $brandVoiceSnapshot = $brandVoice !== null ? [
            'business_type' => $industry?->industry ?? '',
            'business_type_label' => $this->businessTypeLabel($industry?->industry),
            'tone' => $brandVoice->tone,
            'approved_phrases' => $brandVoice->approved_phrases ?? [],
            'forbidden_phrases' => $brandVoice->forbidden_phrases ?? [],
            'compliance_notes' => $brandVoice->compliance_notes,
            'default_apology_style' => $brandVoice->default_apology_style,
        ] : null;

        $aiSnapshot = $aiSetting !== null ? [
            'enabled' => $aiSetting->enabled,
            'approval_mode' => $aiSetting->approval_mode,
            'require_approval_for_rating_lte' => $aiSetting->require_approval_for_rating_lte,
            'allow_ai_for_high_risk' => $aiSetting->allow_ai_for_high_risk,
            'allow_ai_for_critical_risk' => $aiSetting->allow_ai_for_critical_risk,
            'publishing_safety' => 'always_review',
        ] : null;

        return [
            'version' => self::TRIAGE_VERSION,
            'generated_at' => now()->toIso8601String(),
            'source' => self::SOURCE_DETERMINISTIC,
            'model' => null,
            'brand_voice_snapshot' => $brandVoiceSnapshot,
            'ai_reply_snapshot' => $aiSnapshot,
            'biggest_risk_label' => $biggestRisk,
            'severity' => $severity,
            'recommended_next_step' => $nextStep,
            'why_this_alert_exists' => $evidence,
            'secondary_signals' => $signals,
            'public_reply_allowed' => $publicReplyAllowed,
            'human_review_required' => $humanReviewRequired,
            'internal_manager_guidance' => $this->managerGuidance($biggestRisk, $severity, $brandVoice),
            'quality_flags' => $qualityFlags,
            'review_text' => Str::limit($text, 500),
            'rating' => $rating,
            'is_rating_only' => $isRatingOnly,
        ];
    }

    private function managerGuidance(string $biggestRisk, string $severity, ?BrandVoiceSetting $brandVoice): string
    {
        $tone = $brandVoice?->tone ?? 'professional';

        $base = match ($biggestRisk) {
            'Service recovery risk' => 'Review refund/payment options. ',
            'Event operations risk' => 'Review event/reservation operations. ',
            'Compliance concern' => 'Review policies for compliance. ',
            'Staff/service risk' => 'Review staff/service handling. ',
            'Reputation risk' => 'Assess brand impact before responding. ',
            'Keyword match' => 'Check keyword match context. ',
            'Low rating' => 'Monitor for patterns. ',
            'Low urgency' => 'No immediate action needed. ',
            default => 'Review and triage. ',
        };

        $base .= "Use {$tone} tone when replying.";

        if ($severity === 'critical') {
            $base .= ' Escalate to senior management.';
        }

        return $base;
    }

    private function businessTypeLabel(?string $industry): string
    {
        return match ($industry) {
            'healthcare' => 'Healthcare',
            'dental' => 'Dental',
            'med_spa' => 'Med Spa',
            'spa_salon' => 'Spa & Salon',
            'beauty_salon' => 'Beauty Salon',
            'barbershop' => 'Barbershop',
            'nail_salon' => 'Nail Salon',
            'gym' => 'Gym',
            'fitness_studio' => 'Fitness Studio',
            'yoga_studio' => 'Yoga Studio',
            'martial_arts' => 'Martial Arts',
            'wellness_center' => 'Wellness Center',
            'hotel' => 'Hotel',
            'restaurant' => 'Restaurant',
            'cafe' => 'Cafe',
            'bar_pub' => 'Bar / Pub',
            'retail' => 'Retail',
            default => (string) ($industry ?? ''),
        };
    }
}
